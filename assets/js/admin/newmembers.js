/*
 * The new members (templates/admin/newmembers/list.html.twig): an added country or language filters at once, members
 * are selected for the standard greeting (on the page, or every member of the list; the dialog lists them and sends
 * them in parts to the local or the global greeting), a
 * single greeting opens the message in a new tab and shows as sent here, and a status's Save is enabled once the
 * status changed.
 */
const LIMIT = 50;

const escapeHtml = (value) => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

/*
 * "Add a country" and "Add a language": the select stays in the form (and works without JavaScript), a search field
 * with a list in the site's look takes its place, like the languages of the profile editor. The list shows all
 * choices on focus (they are few); typing keeps those that start with the text, then those that contain it. A pick
 * sets the select and sends the form.
 */
const searchSelect = (select) => {
    const form = select.form;
    const choices = Array.from(select.options)
        .filter((option) => option.value !== '')
        .map((option) => ({ value: option.value, label: option.textContent.trim() }));
    const placeholder = select.options[0] ? select.options[0].textContent.trim() : '';
    const listId = `${select.name}-${Math.random().toString(36).slice(2)}-list`;

    form.classList.add('is-enhanced');
    select.hidden = true;
    select.tabIndex = -1;
    form.insertAdjacentHTML('beforeend', `
        <div class="c-newmembers__search">
            <i class="fas fa-plus" aria-hidden="true"></i>
            <input type="text" class="c-newmembers__search-input" placeholder="${escapeHtml(placeholder)}"
                   aria-label="${escapeHtml(select.getAttribute('aria-label') || placeholder)}" autocomplete="off"
                   role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="${listId}">
        </div>
        <ul class="c-newmembers__results" id="${listId}" role="listbox" hidden></ul>`);
    const input = form.querySelector('.c-newmembers__search-input');
    const results = form.querySelector('.c-newmembers__results');

    let matches = [];
    let active = 0;
    const show = () => {
        results.innerHTML = matches.map((item, position) => `
            <li role="option" class="c-newmembers__result${position === active ? ' is-active' : ''}" data-value="${escapeHtml(item.value)}" aria-selected="${position === active}">
                ${escapeHtml(item.label)}
            </li>`).join('');
        results.hidden = matches.length === 0;
        input.setAttribute('aria-expanded', String(!results.hidden));
        const current = results.querySelector('.is-active');
        if (current) {
            current.scrollIntoView({ block: 'nearest' });
        }
    };
    const find = () => {
        const text = input.value.trim().toLowerCase();
        const starts = choices.filter((item) => item.label.toLowerCase().startsWith(text));
        const contains = choices.filter((item) => !item.label.toLowerCase().startsWith(text) && item.label.toLowerCase().includes(text));
        matches = starts.concat(contains);
        active = 0;
        show();
    };
    const close = () => {
        matches = [];
        show();
    };
    const pick = (value) => {
        select.value = value;
        input.value = choices.find((item) => item.value === value)?.label ?? input.value;
        close();
        form.requestSubmit();
    };

    input.addEventListener('focus', find);
    input.addEventListener('input', find);
    input.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (results.hidden) {
                find();
            } else if (matches.length) {
                active = (active + 1) % matches.length;
                show();
            }
        } else if (event.key === 'ArrowUp' && matches.length) {
            event.preventDefault();
            active = (active - 1 + matches.length) % matches.length;
            show();
        } else if (event.key === 'Enter') {
            // only a choice sends the form
            event.preventDefault();
            if (matches[active]) {
                pick(matches[active].value);
            }
        } else if (event.key === 'Escape') {
            close();
        }
    });
    results.addEventListener('mousedown', (event) => {
        const item = event.target.closest('[data-value]');
        if (item) {
            event.preventDefault();
            pick(item.dataset.value);
        }
    });
    input.addEventListener('blur', close);
};

document.querySelectorAll('.js-newmembers-add').forEach(searchSelect);

document.querySelectorAll('.js-newmembers-greeting').forEach((form) => {
    form.addEventListener('submit', () => {
        // after the browser took the form to the new tab
        setTimeout(() => {
            const sent = document.createElement('span');
            sent.className = 'c-newmembers__sent';
            sent.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i>';
            sent.append(form.dataset.sent);
            form.replaceWith(sent);
        });
    });
});

document.querySelectorAll('.js-newmembers-status').forEach((form) => {
    const select = form.querySelector('select');
    const save = form.querySelector('button');
    const initial = select.value;
    const update = () => {
        const changed = select.value !== initial;
        save.disabled = !changed;
        save.classList.toggle('is-changed', changed);
    };
    select.addEventListener('change', update);
    update();
});

const picks = [...document.querySelectorAll('.js-newmembers-pick')];
const all = document.querySelector('.js-newmembers-all');
const allLabel = document.querySelector('.js-newmembers-all-label');
const open = document.querySelector('.js-newmembers-open');
const dialog = document.querySelector('.js-newmembers-dialog');
const everyoneBar = document.querySelector('.js-newmembers-everyone');

// every member of the list (all pages), once "Select all N" was clicked; null: the checked ones of the page
let everyone = null;

const selected = () => picks.filter((pick) => pick.checked);
const selectedUsernames = () => everyone ?? selected().map((pick) => pick.value);

const showEveryoneBar = () => {
    if (!everyoneBar) {
        return;
    }
    const text = everyoneBar.querySelector('span');
    const link = everyoneBar.querySelector('button');
    const pageChecked = picks.length > 0 && selected().length === picks.length;
    everyoneBar.hidden = !pageChecked && everyone === null;
    text.textContent = everyone === null ? everyoneBar.dataset.page : everyoneBar.dataset.selected;
    link.textContent = everyone === null ? everyoneBar.dataset.select : everyoneBar.dataset.clear;
};

const updateSelection = () => {
    const count = selectedUsernames().length;
    const onPage = selected().length;
    if (all) {
        all.checked = onPage > 0 && onPage === picks.length;
        all.indeterminate = onPage > 0 && onPage < picks.length;
        allLabel.textContent = count === 0 ? allLabel.dataset.none : allLabel.dataset.some.replace('%count%', count);
    }
    if (open) {
        open.disabled = count === 0;
        open.querySelector('span').textContent = count === 0 ? open.dataset.none : open.dataset.some.replace('%count%', count);
    }
    showEveryoneBar();
};

const clearEveryone = () => {
    everyone = null;
};

picks.forEach((pick) => {
    pick.addEventListener('change', () => {
        // unchecking one of the page leaves "every member of the list"
        clearEveryone();
        updateSelection();
    });
});

all?.addEventListener('change', () => {
    clearEveryone();
    picks.forEach((pick) => {
        pick.checked = all.checked;
    });
    updateSelection();
});

everyoneBar?.querySelector('button').addEventListener('click', (event) => {
    const link = event.currentTarget;
    if (everyone !== null) {
        clearEveryone();
        picks.forEach((pick) => {
            pick.checked = false;
        });
        updateSelection();

        return;
    }
    link.disabled = true;
    fetch(everyoneBar.dataset.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then((response) => {
            if (!response.ok) {
                throw new Error(`usernames answered ${response.status}`);
            }
            return response.json();
        })
        .then((data) => {
            everyone = data.usernames || [];
            picks.forEach((pick) => {
                pick.checked = true;
            });
        })
        .catch((error) => {
            console.error(error);
            everyoneBar.querySelector('span').textContent = everyoneBar.dataset.failed;
        })
        .finally(() => {
            link.disabled = false;
            updateSelection();
        });
});

if (dialog) {
    const form = dialog.querySelector('form');
    const title = dialog.querySelector('.c-newmembers-dialog__title');
    const chips = dialog.querySelector('.js-newmembers-chips');
    const submit = dialog.querySelector('.js-newmembers-submit');
    const submitButton = submit.closest('button');
    const error = dialog.querySelector('.js-newmembers-error');
    // the chips shown, then "+N more"
    const CHIPS = 40;

    const chip = (username) => {
        const element = document.createElement('span');
        element.className = 'c-newmembers-dialog__chip';
        const img = document.createElement('img');
        img.src = chips.dataset.avatar.replace('__username__', encodeURIComponent(username));
        img.alt = '';
        img.width = 20;
        img.height = 20;
        img.loading = 'lazy';
        element.append(img, username);

        return element;
    };

    let usernames = [];
    open.addEventListener('click', () => {
        usernames = selectedUsernames();
        const counted = (element) => (usernames.length === 1 ? element.dataset.one : element.dataset.label.replace('%count%', usernames.length));
        title.textContent = counted(title);
        submit.textContent = counted(submit);
        error.hidden = true;
        const shown = usernames.slice(0, CHIPS).map(chip);
        if (usernames.length > CHIPS) {
            const more = document.createElement('span');
            more.className = 'c-newmembers-dialog__chip c-newmembers-dialog__chip--more';
            more.textContent = chips.dataset.more.replace('%count%', usernames.length - CHIPS);
            shown.push(more);
        }
        chips.replaceChildren(...shown);
        dialog.showModal();
    });

    dialog.querySelectorAll('.js-newmembers-close').forEach((button) => {
        button.addEventListener('click', () => dialog.close());
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    dialog.querySelectorAll('.js-newmembers-kind').forEach((radio) => {
        radio.addEventListener('change', () => {
            form.action = form.dataset[radio.value];
            dialog.querySelectorAll('.js-newmembers-kind').forEach((other) => {
                other.closest('label').classList.toggle('is-active', other.checked);
            });
        });
    });

    /*
     * Sending: the members go LIMIT at a time (each part is a short request: every message sends its mail at once),
     * the button counts them; the last part adds the confirmation and the page goes back to the list.
     */
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submitButton.disabled) {
            return;
        }
        submitButton.disabled = true;
        error.hidden = true;
        const parts = [];
        for (let start = 0; start < usernames.length; start += LIMIT) {
            parts.push(usernames.slice(start, start + LIMIT));
        }
        let sent = 0;
        let done = 0;
        let redirect = null;
        try {
            for (let index = 0; index < parts.length; index += 1) {
                submit.textContent = submit.dataset.sending.replace('%done%', sent).replace('%count%', usernames.length);
                const data = new FormData(form);
                data.delete('usernames[]');
                parts[index].forEach((username) => data.append('usernames[]', username));
                data.append('before', String(sent));
                if (index === parts.length - 1) {
                    data.append('last', '1');
                }
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: data,
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    throw new Error(`greeting answered ${response.status}`);
                }
                const answer = await response.json();
                sent += answer.sent;
                done += parts[index].length;
                redirect = answer.redirect;
            }
            window.location.href = redirect || window.location.href;
        } catch (failure) {
            console.error(failure);
            error.textContent = error.dataset.text.replace('%count%', sent);
            error.hidden = false;
            submitButton.disabled = false;
            // the members already greeted are left out of a second try
            usernames = usernames.slice(done);
            submit.textContent = submit.dataset.label.replace('%count%', usernames.length);
        }
    });
}

updateSelection();

/* The filters' fold: open or closed as the volunteer left it */
document.querySelectorAll('.js-newmembers-fold').forEach((fold) => {
    const key = 'newmembers.filters.open';
    try {
        if (localStorage.getItem(key) === '1') {
            fold.open = true;
        }
        fold.addEventListener('toggle', () => localStorage.setItem(key, fold.open ? '1' : '0'));
    } catch {
        // no storage (private mode): closed each time
    }
});

/* Select mode: "Select" shows the checkboxes and the greeting bar, "Cancel" hides them and clears the selection */
const card = document.querySelector('.js-newmembers-card');
const selectToggle = document.querySelector('.js-newmembers-select');
if (card && selectToggle) {
    const label = selectToggle.querySelector('span');
    card.classList.add('has-select-mode');
    selectToggle.hidden = false;
    selectToggle.addEventListener('click', () => {
        const on = card.classList.toggle('is-selecting');
        selectToggle.classList.toggle('is-active', on);
        selectToggle.setAttribute('aria-pressed', on ? 'true' : 'false');
        label.textContent = on ? selectToggle.dataset.cancel : selectToggle.dataset.select;
        if (!on) {
            clearEveryone();
            picks.forEach((pick) => {
                pick.checked = false;
            });
            updateSelection();
        }
    });
}

/* A long text: three lines, then Read more / Show less */
document.querySelectorAll('.js-newmembers-summary').forEach((summary) => {
    const more = summary.parentElement.querySelector('.js-newmembers-more');
    if (!more || summary.scrollHeight <= summary.clientHeight + 1) {
        return;
    }
    more.hidden = false;
    more.addEventListener('click', () => {
        const open = summary.parentElement.classList.toggle('is-open');
        more.textContent = open ? more.dataset.less : more.dataset.more;
    });
});

/* Display: the details the cards show, everything by default; the hidden ones are kept in the browser */
const display = document.querySelector('.js-newmembers-display');
if (card && display) {
    const key = 'newmembers.display.hidden';
    const boxes = [...display.querySelectorAll('input[type="checkbox"]')];
    let hidden = [];
    try {
        hidden = JSON.parse(localStorage.getItem(key) || '[]');
    } catch {
        hidden = [];
    }
    const apply = () => {
        boxes.forEach((box) => {
            card.classList.toggle(`hide-${box.value}`, !box.checked);
        });
    };
    boxes.forEach((box) => {
        box.checked = !hidden.includes(box.value);
        box.addEventListener('change', () => {
            apply();
            try {
                localStorage.setItem(key, JSON.stringify(boxes.filter((item) => !item.checked).map((item) => item.value)));
            } catch {
                // no storage (private mode): for this visit only
            }
        });
    });
    apply();
    display.hidden = false;
    document.addEventListener('click', (event) => {
        if (display.open && !display.contains(event.target)) {
            display.open = false;
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && display.open) {
            display.open = false;
            display.querySelector('summary').focus();
        }
    });
}

/* The searched text marked on the cards, as the server finds it (anywhere, case aside); a bio with a mark opens */
const findField = document.querySelector('#c-newmembers-q');
const searched = findField ? findField.value.trim() : '';
if (searched !== '') {
    const regexp = new RegExp(searched.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'giu');
    document.querySelectorAll('.c-newmembers__name a, .c-newmembers__meta, .c-newmembers__email, .c-newmembers__summary').forEach((part) => {
        const walker = document.createTreeWalker(part, NodeFilter.SHOW_TEXT);
        const nodes = [];
        while (walker.nextNode()) {
            nodes.push(walker.currentNode);
        }
        nodes.forEach((node) => {
            const text = node.nodeValue;
            regexp.lastIndex = 0;
            if (!regexp.test(text)) {
                return;
            }
            const fragment = document.createDocumentFragment();
            let last = 0;
            text.replace(regexp, (match, offset) => {
                fragment.append(text.slice(last, offset));
                const mark = document.createElement('mark');
                mark.className = 'c-newmembers__mark';
                mark.textContent = match;
                fragment.append(mark);
                last = offset + match.length;
                return match;
            });
            fragment.append(text.slice(last));
            node.replaceWith(fragment);
        });
    });
    document.querySelectorAll('.c-newmembers__bio').forEach((bio) => {
        const more = bio.querySelector('.js-newmembers-more');
        if (bio.querySelector('.c-newmembers__mark') && more && !more.hidden) {
            more.click();
        }
    });
}

/* The search's cross: shown with text in the field; empties it, or shows the whole list again after a search */
const findClear = document.querySelector('.js-newmembers-find-clear');
if (findField && findClear) {
    findField.addEventListener('input', () => {
        findClear.hidden = findField.value === '' && findClear.dataset.searched !== '1';
    });
    findClear.addEventListener('click', () => {
        if (findClear.dataset.searched === '1') {
            window.location.href = findClear.dataset.href;

            return;
        }
        findField.value = '';
        findClear.hidden = true;
        findField.focus();
    });
}
