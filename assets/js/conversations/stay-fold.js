/*
 * The stay card above the messages of a hosting request or an invitation folds into one line
 * (dates, nights, travellers, status) while the member reads the messages, so they get the room.
 * It opens again from that line, or when the member scrolls back to the oldest message.
 * A conversation opens at the newest message: the card starts folded when there is something to scroll.
 *
 * The messages scroll in a column-reverse box: scrollTop is 0 at the newest message and negative
 * above it, so the distance to the oldest message is (scrollHeight - clientHeight) + scrollTop.
 * Folding gives the messages the card's height: the card only folds when the member is further
 * than that from the oldest message, so folding never brings them back to it (no fold/unfold loop).
 */
const MARGIN = 40; // px beyond the card's height before it folds
const AFTER_OPEN = 80; // px the member scrolls after opening it by hand before it folds again

const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function initCard(card) {
    if (card.dataset.foldReady) {
        return;
    }
    const box = card.closest('.c-inbox__pane, .c-contact--thread');
    const thread = box ? box.querySelector('.c-inbox-thread') : null;
    const mini = card.querySelector('.js-stay-unfold');
    if (!thread || !mini) {
        return; // the card outside a conversation (front page): it stays as it is
    }
    card.dataset.foldReady = '1';
    mini.hidden = false;

    let folded = false;
    let busy = false; // during the animation the scroll events come from the height change
    let openedAt = null; // where the member was when they opened it by hand
    let delta = 0; // what folding gives to the messages

    const fromTop = () => Math.max(0, thread.scrollHeight - thread.clientHeight + thread.scrollTop);
    const fromBottom = () => Math.abs(thread.scrollTop);

    const measure = () => {
        const height = card.offsetHeight;
        card.classList.toggle('is-folded', !folded);
        const other = card.offsetHeight;
        card.classList.toggle('is-folded', folded);
        delta = Math.abs(height - other);
    };

    const set = (fold, animate = true) => {
        if (fold === folded) {
            return;
        }
        const from = card.offsetHeight;
        folded = fold;
        card.classList.toggle('is-folded', fold);
        mini.setAttribute('aria-expanded', fold ? 'false' : 'true');
        if (!animate || reduceMotion() || !card.animate) {
            return;
        }
        const to = card.offsetHeight;
        busy = true;
        card.style.overflow = 'hidden';
        const animation = card.animate(
            [{ height: `${from}px`, opacity: fold ? 1 : 0.6 }, { height: `${to}px`, opacity: 1 }],
            { duration: 220, easing: 'cubic-bezier(0.2, 0.7, 0.2, 1)' },
        );
        const done = () => {
            card.style.overflow = '';
            busy = false;
        };
        animation.onfinish = done;
        animation.oncancel = done;
    };

    measure();
    // Opens at the newest message: folded straight away when the messages are long enough
    if (fromTop() > delta + MARGIN) {
        set(true, false);
    }

    let lastTop = fromTop();
    thread.addEventListener('scroll', () => {
        const top = fromTop();
        const goingUp = top < lastTop;
        lastTop = top;
        if (busy) {
            return;
        }
        if (folded) {
            if (top < 4 && goingUp) {
                openedAt = null;
                set(false);
            }
            return;
        }
        if (openedAt !== null && Math.abs(fromBottom() - openedAt) < AFTER_OPEN) {
            return;
        }
        if (top > delta + MARGIN) {
            openedAt = null;
            set(true);
        }
    }, { passive: true });

    mini.addEventListener('click', () => {
        openedAt = fromBottom();
        set(false);
        // Keyboard: the focus goes to the card's first button once it is open
        const first = card.querySelector('.c-stay2__full button, .c-stay2__full a, .c-stay2__full summary');
        if (first && document.activeElement === mini) {
            first.focus({ preventScroll: true });
        }
    });

    // A new size (rotation, window resized): measured again
    window.addEventListener('resize', () => {
        if (!busy) {
            measure();
        }
    }, { passive: true });
}

export function initStayFold() {
    document.querySelectorAll('.js-stay-fold').forEach(initCard);
}
