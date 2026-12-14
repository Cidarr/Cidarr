<?php

use App\Data\ProxySettings;
use App\Enums\AuthenticationRequired;
use App\Enums\LogLevel;
use App\Http\Integrations\Arr\ArrConnector;
use App\Http\Integrations\GitHub\GitHubConnector;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

test('settings overview page renders all settings sections', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('settings/Index'));
});

test('regenerates the API key to a new 32-character hex key', function () {
    $user = User::factory()->create();
    $before = '';

    $this->actingAs($user)
        ->get(route('settings.general.edit'))
        ->assertInertia(function (Assert $page) use (&$before): void {
            $before = (string) $page->toArray()['props']['apiKey'];
        });

    $this->actingAs($user)
        ->from(route('settings.general.edit'))
        ->post(route('settings.general.api-key.regenerate'))
        ->assertRedirect(route('settings.general.edit'))
        ->assertInertiaFlash('toast.type', 'success');

    $this->actingAs($user)
        ->get(route('settings.general.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('apiKey', fn (string $after): bool => $after !== $before && strlen($after) === 32 && ctype_xdigit($after)),
        );
});

test('an empty new password keeps the current password', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertSessionHasNoErrors();

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});

test('switching away from external requires a username and password when none exist', function () {
    AuthenticationRequired::External->save();

    $this->put(route('settings.general.update'), [
        'authentication_required' => 'enabled',
    ])->assertSessionHasErrors(['username', 'password']);

    expect(AuthenticationRequired::current())->toBe(AuthenticationRequired::External);
});

test('switching away from external creates the user and logs it in', function () {
    AuthenticationRequired::External->save();

    $this->put(route('settings.general.update'), [
        'authentication_required' => 'enabled',
        'username' => 'jelle',
        'password' => 'secret-password',
        'password_confirmation' => 'secret-password',
    ])->assertSessionHasNoErrors();

    $user = User::sole();
    expect($user->username)->toBe('jelle')
        ->and(AuthenticationRequired::current())->toBe(AuthenticationRequired::Enabled);
    $this->assertAuthenticatedAs($user);
});

test('switching to external keeps the existing credentials', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'external',
        ])->assertSessionHasNoErrors();

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and(AuthenticationRequired::current())->toBe(AuthenticationRequired::External);
});

test('shares instance name and uses normalized application URL as default Cidarr URL', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('settings.general.edit'))
        ->put(route('settings.general.update'), [
            'instance_name' => 'Cidarr 4K',
            'application_url' => 'https://cidarr.example.com/',
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'log_level' => 'debug',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get(route('settings.arr.index', 'radarr'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('instanceName', 'Cidarr 4K')
            ->where('defaultCidarrUrl', 'https://cidarr.example.com'),
        );
});

test('applies certificate validation for local vs remote arr hosts and updates runtime logging config', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'certificate_validation' => 'disabled_for_local_addresses',
            'log_level' => 'warning',
            'log_retention_days' => 30,
        ])
        ->assertSessionHasNoErrors();

    $localConnector = new ArrConnector('https://radarr:7878', 'key');
    $remoteConnector = new ArrConnector('https://radarr.example.com', 'key');

    expect($localConnector->config()->get('verify'))->toBeFalse()
        ->and($remoteConnector->config()->get('verify'))->toBeTrue()
        ->and(LogLevel::current())->toBe(LogLevel::Warning)
        ->and(config('logging.channels.daily.level'))->toBe('warning')
        ->and(config('logging.channels.daily.max_files'))->toBe(30);
});

test('rejects invalid CIDR ranges in trusted networks', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'trusted_networks' => '172.17.0.1, not-a-cidr/99',
        ])
        ->assertSessionHasErrors('trusted_networks');
});

test('saves proxy settings encrypted, hides the password from the browser, and applies proxy routing with bypasses', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'proxy_enabled' => true,
            'proxy_type' => 'socks5',
            'proxy_hostname' => 'proxy.lan',
            'proxy_port' => 1080,
            'proxy_username' => 'alice',
            'proxy_password' => 's3cr@t',
            'proxy_bypass_filter' => '*.internal.example, 198.51.100.0/24, exact.example.org',
            'proxy_bypass_local_addresses' => true,
        ])
        ->assertSessionHasNoErrors();

    expect(Setting::read(ProxySettings::PASSWORD))->not->toContain('s3cr@t');

    $this->actingAs($user)
        ->get(route('settings.general.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('proxyEnabled', true)
            ->where('proxyType', 'socks5')
            ->where('proxyHostname', 'proxy.lan')
            ->where('proxyPort', 1080)
            ->where('proxyUsername', 'alice')
            ->where('hasProxyPassword', true)
            ->missing('proxyPassword'),
        )
        ->assertDontSee('s3cr@t');

    $expectedProxy = 'socks5h://alice:s3cr%40t@proxy.lan:1080';

    expect(new ArrConnector('https://radarr.example.com', 'key')->config()->get('proxy'))->toBe($expectedProxy)
        ->and(new GitHubConnector()->config()->get('proxy'))->toBe($expectedProxy)
        ->and(new ArrConnector('http://radarr:7878', 'key')->config()->get('proxy'))->toBeNull()
        ->and(new ArrConnector('https://app.internal.example', 'key')->config()->get('proxy'))->toBeNull()
        ->and(new ArrConnector('https://198.51.100.42:7878', 'key')->config()->get('proxy'))->toBeNull()
        ->and(new ArrConnector('https://exact.example.org', 'key')->config()->get('proxy'))->toBeNull();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'proxy_enabled' => true,
            'proxy_type' => 'http',
            'proxy_hostname' => 'proxy.lan',
            'proxy_port' => 8080,
            'proxy_username' => 'alice',
            'proxy_password' => '',
            'proxy_bypass_local_addresses' => false,
        ])
        ->assertSessionHasNoErrors();

    expect(new ArrConnector('http://radarr:7878', 'key')->config()->get('proxy'))->toBe('http://alice:s3cr%40t@proxy.lan:8080');

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'proxy_enabled' => true,
            'proxy_type' => 'http',
            'proxy_hostname' => 'proxy.lan',
            'proxy_port' => 8080,
            'proxy_username' => 'alice',
            'proxy_password' => '',
            'clear_proxy_password' => true,
            'proxy_bypass_local_addresses' => false,
        ])
        ->assertSessionHasNoErrors();

    expect(ProxySettings::current()->username)->toBe('alice')
        ->and(ProxySettings::current()->password)->toBe('')
        ->and(new ArrConnector('http://radarr:7878', 'key')->config()->get('proxy'))->toBe('http://proxy.lan:8080');
});

test('requires a proxy hostname and port when proxy is enabled', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'proxy_enabled' => true,
            'proxy_type' => 'http',
            'proxy_hostname' => '',
            'proxy_port' => '',
        ])
        ->assertSessionHasErrors(['proxy_hostname', 'proxy_port']);
});

test('ignores invalid dependent proxy fields when proxy is disabled', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put(route('settings.general.update'), [
            'authentication_required' => 'enabled',
            'username' => $user->username,
            'proxy_enabled' => false,
            'proxy_type' => 'invalid-type',
            'proxy_hostname' => '',
            'proxy_port' => 99999,
        ])
        ->assertSessionHasNoErrors();

    expect(ProxySettings::current()->enabled)->toBeFalse();
});
