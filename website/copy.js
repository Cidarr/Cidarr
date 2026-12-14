if (navigator.clipboard) {
    document.querySelectorAll('.panel').forEach((panel) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'copy';
        button.textContent = 'Copy';
        button.setAttribute('aria-live', 'polite');

        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(
                    panel.querySelector('code').textContent,
                );
                button.textContent = 'Copied';
            } catch {
                button.textContent = 'Copy failed';
            }

            setTimeout(() => {
                button.textContent = 'Copy';
            }, 2000);
        });

        panel.append(button);
    });
}
