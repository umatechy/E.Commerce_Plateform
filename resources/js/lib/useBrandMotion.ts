import { useEffect, type RefObject } from 'react';

/**
 * UT1 — the motion of the Umar Techy look (umartechy.com), for the
 * platform's own pages. Inside `root`:
 *
 * - `.ut-card` elements get a glow that follows the pointer (--mx, --my);
 * - `[data-reveal]` elements below the fold rise into view when scrolled
 *   to; the attribute's value is a delay in ms, for a stagger.
 *
 * Nothing is hidden before this runs, so the page reads in full without
 * JavaScript and for crawlers; an element is hidden only once an observer
 * is ready to show it again. With prefers-reduced-motion nothing moves.
 */
export function useBrandMotion(root: RefObject<HTMLElement | null>): void {
  useEffect(() => {
    const el = root.current;
    if (!el) return;

    const move = (event: PointerEvent) => {
      const card = (event.target as Element | null)?.closest?.('.ut-card') as HTMLElement | null;
      if (!card || !el.contains(card)) return;
      const rect = card.getBoundingClientRect();
      card.style.setProperty('--mx', `${event.clientX - rect.left}px`);
      card.style.setProperty('--my', `${event.clientY - rect.top}px`);
    };
    el.addEventListener('pointermove', move, { passive: true });

    let observer: IntersectionObserver | undefined;
    const timers: number[] = [];
    const reduce = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!reduce && 'IntersectionObserver' in window) {
      const show = (item: HTMLElement) => {
        const delay = Number(item.dataset.reveal) || 0;
        item.style.setProperty('--ut-delay', `${delay}ms`);
        item.classList.add('ut-reveal-in');
        item.classList.remove('ut-reveal-pending');
        // The transition's own classes go once it has run, so hover effects keep their transitions.
        timers.push(window.setTimeout(() => item.classList.remove('ut-reveal-in'), delay + 800));
      };
      observer = new IntersectionObserver(
        (entries) => {
          entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            observer?.unobserve(entry.target);
            show(entry.target as HTMLElement);
          });
        },
        { rootMargin: '0px 0px -8% 0px', threshold: 0.08 },
      );
      el.querySelectorAll<HTMLElement>('[data-reveal]').forEach((item) => {
        // Only what is still below the fold: what is already on screen never blinks.
        if (item.getBoundingClientRect().top <= window.innerHeight) return;
        item.classList.add('ut-reveal-pending');
        observer?.observe(item);
      });
    }

    return () => {
      el.removeEventListener('pointermove', move);
      observer?.disconnect();
      timers.forEach((t) => window.clearTimeout(t));
      el.querySelectorAll('.ut-reveal-pending').forEach((item) => item.classList.remove('ut-reveal-pending'));
    };
  }, [root]);
}
