{{--
    While a public page is being put together for the first time: the
    theme's own background over it and, only if that takes more than a
    moment, three river pebbles that settle one after another over a ripple.
    It lifts as soon as the page's first view is ready
    (resources/js/lib/arrival.ts), never later than ENOUGH there, and
    whatever becomes of the scripts it is gone after eight seconds by its
    own style. It takes no press and says nothing to a screen reader. Only
    a document load has one: going from page to page is the page
    transition's (docs/motion.md).

    Its style is here, not in app.css, so that it holds where that file
    does not arrive. The colours are the theme's tokens, which are in the
    page before it.
--}}
<style>
    .arrival {
        position: fixed;
        inset: 0;
        z-index: 100;
        display: grid;
        place-items: center;
        background-color: var(--background);
        color: var(--foreground);
        pointer-events: none;
        transition: opacity 420ms cubic-bezier(0.4, 0, 0.2, 1);
        animation: arrival-over 1ms linear 8s forwards;
    }

    .arrival[data-lifting] {
        opacity: 0;
    }

    .arrival svg {
        width: 10rem;
        height: auto;
        overflow: visible;
    }

    .arrival__stone {
        /* Of one solid colour each, so that no seam shows where two meet. */
        fill: color-mix(in oklab, var(--foreground) var(--arrival-ink), var(--background));
        opacity: 0;
        animation: arrival-settle 900ms cubic-bezier(0.2, 0.7, 0.2, 1) forwards;
    }

    .arrival__stone:nth-of-type(1) {
        --arrival-ink: 30%;
        animation-delay: 300ms;
    }

    .arrival__stone:nth-of-type(2) {
        --arrival-ink: 44%;
        animation-delay: 560ms;
    }

    .arrival__stone:nth-of-type(3) {
        --arrival-ink: 20%;
        animation-delay: 820ms;
    }

    .arrival__ripple {
        fill: none;
        stroke: currentColor;
        stroke-width: 0.75;
        opacity: 0;
        transform-origin: 80px 59px;
        animation: arrival-ripple 3600ms cubic-bezier(0.2, 0.6, 0.3, 1) 1100ms infinite;
    }

    .arrival__ripple:last-of-type {
        animation-delay: 2300ms;
    }

    @keyframes arrival-settle {
        from {
            opacity: 0;
            translate: 0 -5px;
        }

        to {
            opacity: 1;
            translate: none;
        }
    }

    @keyframes arrival-ripple {
        from {
            opacity: 0;
            transform: scale(0.55);
        }

        30% {
            opacity: 0.3;
        }

        to {
            opacity: 0;
            transform: scale(1.25);
        }
    }

    /* Hidden from its first moment to its last: an end that is only
       rounded to (Chromium, 8000.9999 of 8001 ms) must not leave it there. */
    @keyframes arrival-over {
        from,
        to {
            visibility: hidden;
        }
    }

    /* Still, for a visitor who asks for that: the stones are there after
       the same moment, and it lifts at once. (Important, with more weight,
       against the rule in app.css that stops every animation.) */
    @keyframes arrival-there {
        to {
            opacity: 1;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        html .arrival {
            transition: none !important;
            animation: arrival-over 1ms linear 8s forwards !important;
        }

        html .arrival .arrival__stone {
            animation: arrival-there 1ms linear 300ms forwards !important;
        }
    }

    @media print {
        .arrival {
            display: none;
        }
    }
</style>
<noscript data-arrival-unneeded>
    <style>
        .arrival {
            display: none;
        }
    </style>
</noscript>
<div class="arrival" data-arrival aria-hidden="true">
    {{-- The pebbles are the outlines of the home page's collections (CategoryCard). --}}
    <svg viewBox="0 0 160 72" width="160" height="72" focusable="false">
        <ellipse class="arrival__ripple" cx="80" cy="59" rx="62" ry="7" />
        <path class="arrival__stone" transform="translate(20 23) scale(0.17 0.13)" d="M263.6 103.3 Q284.5 145.0 269.4 191.9 Q254.3 238.8 202.1 246.5 Q150.0 254.2 104.4 240.7 Q58.7 227.2 29.3 186.1 Q-0.0 145.0 25.2 100.2 Q50.4 55.4 100.2 44.2 Q150.0 33.1 196.4 47.3 Q242.7 61.5 263.6 103.3 Z" />
        <path class="arrival__stone" transform="translate(55 9) scale(0.21 0.185)" d="M262.8 102.9 Q282.1 145.0 261.1 185.6 Q240.2 226.1 195.1 242.1 Q150.0 258.0 97.5 248.7 Q45.0 239.5 28.4 192.3 Q11.8 145.0 30.8 99.9 Q49.8 54.9 99.9 38.1 Q150.0 21.3 196.7 41.1 Q243.5 60.9 262.8 102.9 Z" />
        <path class="arrival__stone" transform="translate(107 31) scale(0.12 0.1)" d="M263.6 105.8 Q290.1 145.0 262.9 183.6 Q235.7 222.1 192.8 241.5 Q150.0 261.0 105.0 243.5 Q60.0 226.0 33.5 185.5 Q6.9 145.0 28.5 100.1 Q50.1 55.1 100.1 33.5 Q150.0 11.9 193.5 39.3 Q237.0 66.7 263.6 105.8 Z" />
        <ellipse class="arrival__ripple" cx="80" cy="59" rx="62" ry="7" />
    </svg>
</div>
