import { DurableObject, WorkerEntrypoint } from 'cloudflare:workers';

const ROOT = 'cidarr-cloud';
const FILES_URL = 'http://files.cidarr';
const MINUTE = 60 * 1000;
const CHECK_INTERVAL = MINUTE;
const LONGEST_SCENE = 120 * MINUTE;
const KEEP_FILES = 2 * 24 * 60 * MINUTE;

const folderOf = (job, scene) =>
    [ROOT, job, scene, ''].filter((part) => part !== undefined).join('/');

export class SceneContainer extends DurableObject {
    async start(job, scene, { instance, instructions }) {
        if (await this.ctx.storage.get('scene')) {
            return;
        }

        const { container } = this.ctx;
        const folder = folderOf(job, scene);

        await this.ctx.storage.put('scene', { folder, startedAt: Date.now() });
        await this.ctx.storage.setAlarm(Date.now() + CHECK_INTERVAL);
        await container.interceptOutboundHttp(
            new URL(FILES_URL).host,
            this.ctx.exports.SceneFiles({ props: { folder } }),
        );

        container.start({
            image: container.images.cidarr,
            instance,
            enableInternet: false,
            entrypoint: [
                'php',
                '/app/artisan',
                'cidarr:encode-cloud-scene',
                FILES_URL,
                JSON.stringify(instructions),
            ],
        });

        this.ctx.waitUntil(container.setInactivityTimeout(LONGEST_SCENE)); // settles only later, so waiting for it here would delay the answer
        this.ctx.waitUntil(
            container.monitor().then(
                () => this.finish('The container stopped without a result.'),
                (error) => this.finish(`The container stopped: ${error}`),
            ),
        );
    }

    // Cloudflare can restart a Durable Object, which loses the monitor above, so an alarm checks the container too.
    async alarm() {
        const scene = await this.ctx.storage.get('scene');
        const isRunning = this.ctx.container.running;

        if (!scene) {
            return;
        }

        if (isRunning && Date.now() - scene.startedAt < LONGEST_SCENE) {
            await this.ctx.storage.setAlarm(Date.now() + CHECK_INTERVAL);

            return;
        }

        await this.finish(
            isRunning
                ? 'Encoding took too long.'
                : 'The container stopped without a result.',
        );
    }

    async finish(problem) {
        const scene = await this.ctx.storage.get('scene');

        if (!scene) {
            return;
        }

        if (!(await this.env.BUCKET.head(`${scene.folder}report`))) {
            await saveReport(
                this.env,
                scene.folder,
                JSON.stringify({ error: problem.slice(0, 500) }),
            );
        }

        await this.stop();
    }

    async stop() {
        await this.ctx.storage.deleteAlarm();
        await this.ctx.storage.deleteAll();

        if (this.ctx.container.running) {
            await this.ctx.container.destroy();
        }
    }
}

export class SceneFiles extends WorkerEntrypoint {
    async fetch(request) {
        const { folder } = this.ctx.props;
        const path = new URL(request.url).pathname.slice(1);

        if (request.method === 'GET' && /^source\/\d+$/.test(path)) {
            return readFile(this.env, folder + path);
        }

        if (request.method === 'PUT' && /^result\/\d+$/.test(path)) {
            await this.env.BUCKET.put(folder + path, request.body);

            return new Response(null, { status: 204 });
        }

        if (request.method === 'PUT' && path === 'report') {
            await saveReport(this.env, folder, await request.text());

            return new Response(null, { status: 204 });
        }

        return new Response('Not found', { status: 404 });
    }
}

async function readFile(env, key) {
    const object = await env.BUCKET.get(key);

    return object
        ? new Response(object.body, {
              headers: { 'Content-Length': String(object.size) },
          })
        : new Response('Not found', { status: 404 });
}

async function saveReport(env, folder, report) {
    await env.BUCKET.put(`${folder}report`, '', { customMetadata: { report } });
}

async function* filesIn(env, prefix) {
    let cursor;

    do {
        const page = await env.BUCKET.list({
            prefix,
            cursor,
            include: ['customMetadata'],
        });
        yield page.objects;
        cursor = page.truncated ? page.cursor : undefined;
    } while (cursor);
}

async function reportsOf(env, job) {
    const reports = {};

    for await (const files of filesIn(env, folderOf(job))) {
        for (const { key, customMetadata } of files) {
            if (customMetadata?.report) {
                reports[sceneOf(key).scene] = JSON.parse(customMetadata.report);
            }
        }
    }

    return reports;
}

function sceneOf(key) {
    const [, job, scene] = key.split('/');

    return { job, scene };
}

async function remove(env, prefix) {
    for await (const files of filesIn(env, prefix)) {
        const keys = files.map(({ key }) => key);
        const scenes = new Map(
            keys
                .map(sceneOf)
                .map((file) => [`${file.job}/${file.scene}`, file]),
        );

        await Promise.all(
            [...scenes.values()].map(({ job, scene }) =>
                containerOf(env, job, scene).stop(),
            ),
        );

        if (keys.length > 0) {
            await env.BUCKET.delete(keys);
        }
    }
}

function containerOf(env, job, scene) {
    return env.SCENES.get(env.SCENES.idFromName(`${job}/${scene}`));
}

// Copies one part of Cidarr's image from Docker Hub to the registry of this account.
async function copyImagePart({
    repository,
    digest,
    size,
    target,
    authorization,
}) {
    const headers = { Authorization: authorization };

    if (
        (await fetch(`${target}/blobs/${digest}`, { method: 'HEAD', headers }))
            .ok
    ) {
        return;
    }

    const { token } = await json(
        `https://auth.docker.io/token?service=registry.docker.io&scope=repository:${repository}:pull`,
    );
    let source = await fetch(
        `https://registry-1.docker.io/v2/${repository}/blobs/${digest}`,
        { headers: { Authorization: `Bearer ${token}` }, redirect: 'manual' },
    );

    if (source.status >= 300 && source.status < 400) {
        source = await fetch(source.headers.get('Location')); // the download server refuses requests that carry the token
    }

    ensureOk(source, 'Docker Hub');

    const started = ensureOk(
        await fetch(`${target}/blobs/uploads/`, { method: 'POST', headers }),
        "Cloudflare's registry",
    );
    const location = new URL(started.headers.get('Location'), target);
    location.searchParams.set('digest', digest);

    const { readable, writable } = new FixedLengthStream(size);
    const [stored] = await Promise.all([
        fetch(location, { method: 'PUT', headers, body: readable }),
        source.body.pipeTo(writable),
    ]);
    ensureOk(stored, "Cloudflare's registry");
}

async function json(url) {
    return ensureOk(await fetch(url), new URL(url).host).json();
}

function ensureOk(response, name) {
    if (!response.ok) {
        throw new Error(`${name} answered with HTTP ${response.status}.`);
    }

    return response;
}

async function isAllowed(request, env) {
    const hash = (value) =>
        crypto.subtle.digest('SHA-256', new TextEncoder().encode(value));

    return (
        Boolean(env.API_KEY) &&
        crypto.subtle.timingSafeEqual(
            await hash(request.headers.get('X-Api-Key') ?? ''),
            await hash(env.API_KEY),
        )
    );
}

export default {
    async fetch(request, env) {
        if (!(await isAllowed(request, env))) {
            return new Response('Unauthorized', { status: 401 });
        }

        const { pathname } = new URL(request.url);

        if (pathname === '/') {
            return Response.json({ app: 'cidarr-cloud', version: env.VERSION });
        }

        if (request.method === 'DELETE' && pathname === '/jobs') {
            await remove(env, `${ROOT}/`);

            return new Response(null, { status: 204 });
        }

        if (request.method === 'POST' && pathname === '/image') {
            try {
                await copyImagePart(await request.json());

                return new Response(null, { status: 204 });
            } catch (error) {
                return Response.json({ error: error.message }, { status: 502 });
            }
        }

        const [, job, scene, part] =
            pathname.match(
                /^\/jobs\/([0-9a-f-]{36})(?:\/(\d+)(?:\/(\d+))?)?$/,
            ) ?? [];
        const target = [job, scene, part].filter(Boolean).length;

        switch (`${request.method} ${target}`) {
            case 'GET 1':
                return Response.json({ reports: await reportsOf(env, job) });
            case 'POST 2':
                await containerOf(env, job, scene).start(
                    job,
                    scene,
                    await request.json(),
                );

                return new Response(null, { status: 204 });
            case 'PUT 3':
                await env.BUCKET.put(
                    `${folderOf(job, scene)}source/${part}`,
                    request.body,
                );

                return new Response(null, { status: 204 });
            case 'GET 3':
                return readFile(env, `${folderOf(job, scene)}result/${part}`);
            case 'DELETE 1':
            case 'DELETE 2':
                await remove(env, folderOf(job, scene));

                return new Response(null, { status: 204 });
            default:
                return new Response('Not found', { status: 404 });
        }
    },

    async scheduled(controller, env) {
        for await (const files of filesIn(env, `${ROOT}/`)) {
            const old = files.filter(
                ({ uploaded }) => Date.now() - uploaded > KEEP_FILES,
            );

            if (old.length > 0) {
                await env.BUCKET.delete(old.map(({ key }) => key));
            }
        }
    },
};
