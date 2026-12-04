/* „Przewiń do góry” (_Core → Ustawienia ogólne): the ring and the percentage follow the scroll, the arrow comes back
   a moment after the page stops; a click goes to the top */
(() => {
    const button = document.querySelector('[data-core-scroll-top]');

    if (!button) {
        return;
    }

    // no colour set in the panel: the colour of the theme's links – the first one readable on the white button
    // (contrast 3:1 or more); links on photos and dark bands (light breadcrumbs, white buttons) are skipped
    if (button.hasAttribute('data-auto-color')) {
        const luminance = (rgb) => {
            const [r, g, b] = rgb.map((v) => {
                const c = v / 255;
                return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
            });
            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const readable = (color) => {
            const rgb = (color.match(/[\d.]+/g) || []).map(Number);
            const alpha = rgb.length > 3 ? rgb[3] : 1;
            return rgb.length >= 3 && alpha > 0.9 && 1.05 / (luminance(rgb.slice(0, 3)) + 0.05) >= 3;
        };
        const links = Array.from(document.querySelectorAll('a[href]')).filter((a) => a !== button && !a.closest('#wpadminbar')).slice(0, 200);
        const color = links.map((a) => getComputedStyle(a).color).find(readable);

        if (color) {
            button.style.setProperty('--core-scroll-top-color', color);
        }
    }

    const bar = button.querySelector('.core-scroll-top__bar');
    const track = button.querySelector('.core-scroll-top__track');
    const percent = button.querySelector('.core-scroll-top__percent');
    const showAfter = parseInt(button.dataset.showAfter, 10) || 0;
    const length = 2 * Math.PI * bar.r.baseVal.value;
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');

    bar.style.strokeDasharray = length;

    let ticking = false;
    let idle = null;

    const update = () => {
        const max = document.documentElement.scrollHeight - window.innerHeight;
        const progress = max > 0 ? Math.min(1, Math.max(0, window.scrollY / max)) : 0;
        const complete = progress > 0.995;
        const done = complete ? length : progress * length;

        bar.style.strokeDashoffset = length - done;
        // the track only where the bar is not – two lines on top of each other look ragged at their edges
        track.style.strokeDasharray = `0 ${done} ${length - done} ${length}`;
        // no percentage (switched off in the panel) – the arrow stays
        if (percent) {
            percent.textContent = `${Math.round(progress * 100)}%`;
        }

        button.classList.toggle('is-complete', complete);
        button.classList.toggle('is-visible', window.scrollY > showAfter);
        ticking = false;
    };

    const queue = () => {
        if (!ticking) {
            ticking = true;
            window.requestAnimationFrame(update);
        }
    };

    update();

    window.addEventListener('scroll', () => {
        queue();
        // the percentage only while scrolling; when the page stops, the arrow comes back
        if (percent) {
            button.classList.add('is-scrolling');
            clearTimeout(idle);
            idle = setTimeout(() => button.classList.remove('is-scrolling'), 800);
        }
    }, { passive: true });

    window.addEventListener('resize', queue);

    // the page can grow after loading (images, lazy sections, an opened answer)
    if ('ResizeObserver' in window) {
        new ResizeObserver(queue).observe(document.body);
    }

    button.addEventListener('click', (event) => {
        event.preventDefault();
        window.scrollTo({ top: 0, behavior: reduced.matches ? 'auto' : 'smooth' });
        // keyboard users land at the top of the page, not on the hidden button
        document.body.setAttribute('tabindex', '-1');
        document.body.focus({ preventScroll: true });
        document.body.removeAttribute('tabindex');
    });
})();
