// SPDX-License-Identifier: GPL-3.0-or-later
define([], function() {
    'use strict';
    return {init: function() {
        const page = document.querySelector('#seledascormpage.seleda-player');
        const button = document.getElementById('toggleFullscreen');
        if (!page || !button || page.dataset.fullscreenReady) return;
        page.dataset.fullscreenReady = '1';
        const active = () => document.fullscreenElement || document.webkitFullscreenElement;
        const update = (expanded) => {
            page.classList.toggle('seleda-expanded', expanded);
            button.classList.toggle('actived', expanded);
            button.setAttribute('aria-pressed', String(expanded));
        };
        const sync = () => update(active() === page);
        document.addEventListener('fullscreenchange', sync);
        document.addEventListener('webkitfullscreenchange', sync);
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !active()) update(false);
        });
        button.addEventListener('click', async function() {
            if (active() === page) {
                await (document.exitFullscreen || document.webkitExitFullscreen).call(document);
            } else if (page.classList.contains('seleda-expanded')) {
                update(false);
            } else {
                const enter = page.requestFullscreen || page.webkitRequestFullscreen;
                try {
                    if (enter) await enter.call(page);
                    else update(true);
                } catch (error) {
                    update(true);
                }
            }
        });
    }};
});
