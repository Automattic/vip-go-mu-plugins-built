/**
 * Encypher > Reader experience.
 *
 * Six jobs, all small:
 *
 * 1. Keep the preview frames out of the admin's keyboard path. Each frame is
 *    inert until the publisher asks to interact with it, so the dialog that
 *    opens inside a card cannot take focus from the settings form or trap Tab.
 * 2. Rebuild the frames from unsaved settings, so a publisher sees the effect
 *    of a choice before storing it. The rebuild is server-side, through the
 *    same builder the page used, so the preview cannot drift from the page.
 * 3. Report any preview that tried to reach the network. A preview must never
 *    run a real check, and a blocked attempt is a defect worth surfacing.
 * 4. Run the section accordions: which are open, remembered in this browser
 *    for this account. A closed panel is hidden, so nothing inside it is
 *    observed, requested or built until the publisher opens it.
 * 5. Say so when a preview cannot be built, and offer another go. A frame that
 *    failed once used to stay blank until the whole page was reloaded, with
 *    nothing on screen to say why.
 * 6. Open one card at a size a publisher can read. A card is the reader
 *    surface at about a third of its size, which shows where a control sits
 *    and not what its dialog says. The pop-out shows the SAME document, the
 *    one the card already holds, in a modal, at both widths, live.
 */
(function () {
    'use strict';

    var config = window.EncypherReaderExperience || {};
    var strings = config.strings || {};
    var form = document.querySelector('.encypher-reader-settings');
    var status = form ? form.querySelector('.encypher-reader-status') : null;
    var debounce = null;

    /**
     * Bumped on every settings change. A build carries the generation it was
     * sent under, so a response that arrives after the publisher moved on is
     * recognised as stale and its frames are rebuilt from the current form.
     */
    var settingsGeneration = 0;

    /** Set once the deferred-frame observer exists, null when unsupported. */
    var frameObserver = null;

    function frames(cardId) {
        return Array.prototype.slice.call(
            document.querySelectorAll('iframe[data-encypher-frame="' + cardId + '"]')
        );
    }

    function setStatus(text) {
        if (status) {
            status.textContent = text;
        }
    }

    function bindInteraction() {
        Array.prototype.forEach.call(
            document.querySelectorAll('.encypher-reader-card__interact'),
            function (button) {
                button.addEventListener('click', function () {
                    var card = button.closest('.encypher-reader-card');
                    if (!card) {
                        return;
                    }
                    var cardFrames = Array.prototype.slice.call(card.querySelectorAll('iframe'));
                    var live = cardFrames.some(function (frame) { return !frame.hasAttribute('inert'); });
                    cardFrames.forEach(function (frame) {
                        if (live) {
                            frame.setAttribute('inert', '');
                        } else {
                            frame.removeAttribute('inert');
                        }
                    });
                    button.textContent = live
                        ? (strings.interact || 'Interact with this preview')
                        : (strings.stop || 'Stop interacting');
                    if (live) {
                        focusQuietly(button);
                    } else if (cardFrames[0]) {
                        focusQuietly(cardFrames[0]);
                    }
                });
            }
        );
    }

    /**
     * Narrow one card's frame to a phone width.
     *
     * The frame is a real browsing context, so narrowing it lays the reader
     * surface out exactly as a phone would, including its media queries. That
     * is why the gallery ships one document per card instead of a second copy
     * at a second width.
     */
    function bindWidth() {
        Array.prototype.forEach.call(
            document.querySelectorAll('.encypher-reader-card__width'),
            function (button) {
                button.addEventListener('click', function () {
                    var card = button.closest('.encypher-reader-card');
                    if (!card) {
                        return;
                    }
                    var narrow = !card.classList.contains('encypher-reader-card--phone');
                    card.classList.toggle('encypher-reader-card--phone', narrow);
                    button.setAttribute('aria-pressed', narrow ? 'true' : 'false');
                    button.textContent = narrow
                        ? (strings.desktopWidth || 'Desktop width')
                        : (strings.phoneWidth || 'Phone width');
                });
            }
        );
    }

    // -----------------------------------------------------------------------
    // Causes
    // -----------------------------------------------------------------------

    /**
     * One reader headline can be reached several ways: an outage, a rate
     * limit, a request that cannot be answered, a file that is too large. The
     * reader reads the same screen for all of them, so the gallery shows one
     * card and the publisher picks a cause to preview the sentence behind it.
     * Picking one rebuilds that card through the ordinary builder.
     */
    function causeSelect(cardId) {
        var card = document.querySelector('.encypher-reader-card[data-encypher-card="' + cardId + '"]');
        return card ? card.querySelector('.encypher-reader-card__cause') : null;
    }

    function causeOf(cardId) {
        var select = causeSelect(cardId);
        return select ? select.value : '';
    }

    /**
     * How many builds each card has been asked for, and which cause each one
     * is actually showing. Together they decide whether an answer that has
     * just arrived is still the one the publisher is waiting for.
     */
    var cardRevision = {};
    var shownCause = {};

    /** Put both cause lists back on the cause that is on screen. */
    function revertCause(cardId) {
        var select = causeSelect(cardId);
        if (!select || !shownCause[cardId]) {
            return;
        }
        select.value = shownCause[cardId];
        var mirror = popout ? popout.querySelector('.encypher-reader-popout__cause') : null;
        if (mirror && popout.getAttribute('data-encypher-popout-card') === cardId) {
            mirror.value = shownCause[cardId];
        }
    }

    /**
     * The sentence naming what a card holds fixed.
     *
     * A cause brings its own pinned settings with it, so the sentence is
     * rebuilt by the server beside the document rather than left reading as
     * whatever the card said when the page was rendered. The element itself
     * is always there, in the place the card puts it, so this fills it or
     * hides it; creating one here appended it below the preview instead.
     */
    function setPinnedNote(cardId, text) {
        if (typeof text !== 'string') {
            return;
        }
        var card = document.querySelector('.encypher-reader-card[data-encypher-card="' + cardId + '"]');
        var note = card ? card.querySelector('.encypher-reader-card__pinned') : null;
        if (!note) {
            return;
        }
        note.textContent = text;
        note.hidden = '' === text;
    }

    function bindCauses() {
        Array.prototype.forEach.call(
            document.querySelectorAll('.encypher-reader-card__cause'),
            function (select) {
                var card = select.closest('.encypher-reader-card');
                var id = card ? card.getAttribute('data-encypher-card') : '';
                if (id) {
                    shownCause[id] = select.value;
                }
                select.addEventListener('change', function () {
                    if (id) {
                        build([id], false);
                    }
                });
            }
        );
    }

    // -----------------------------------------------------------------------
    // The pop-out
    // -----------------------------------------------------------------------

    /**
     * Focus without scrolling.
     *
     * The admin page is long and the dialog is a fixed overlay, so nothing
     * ever has to scroll to reach it. Asking for a scroll anyway moved the
     * screen under the publisher: this is the same defect that dragged the
     * gallery ten thousand pixels down when a preview frame took focus.
     */
    function focusQuietly(node) {
        if (node && typeof node.focus === 'function') {
            node.focus({ preventScroll: true });
        }
    }

    var popout = document.querySelector('[data-encypher-popout]');
    /** The control that opened the pop-out, so focus can go back to it. */
    var popoutOpener = null;

    function popoutPart(selector) {
        return popout ? popout.querySelector(selector) : null;
    }

    /**
     * Give the pop-out the card's own cause list, on the cause it is showing.
     *
     * The card's select stays the one source of truth: the pop-out writes its
     * choice back to it, so the card behind the dialog and the dialog itself
     * can never disagree about which cause is on screen.
     */
    function fillPopoutCauses(cardId) {
        var mirror = popoutPart('.encypher-reader-popout__cause');
        if (!mirror) {
            return;
        }
        var select = causeSelect(cardId);
        while (mirror.firstChild) {
            mirror.removeChild(mirror.firstChild);
        }
        if (!select) {
            mirror.hidden = true;
            return;
        }
        Array.prototype.forEach.call(select.children, function (option) {
            var copy = document.createElement('option');
            copy.value = option.value;
            copy.textContent = option.textContent;
            mirror.appendChild(copy);
        });
        mirror.value = select.value;
        mirror.hidden = false;
    }

    function setPopoutWidth(narrow) {
        var button = popoutPart('.encypher-reader-popout__width');
        popout.classList.toggle('encypher-reader-popout--phone', narrow);
        if (button) {
            button.setAttribute('aria-pressed', narrow ? 'true' : 'false');
            button.textContent = narrow
                ? (strings.desktopWidth || 'Desktop width')
                : (strings.phoneWidth || 'Phone width');
        }
    }

    /**
     * Show one card's preview, large and live.
     *
     * The document is the card's own. A card whose section was never opened
     * holds nothing yet, so it is built first, through the one endpoint every
     * other build goes through; a build that fails marks the card the way any
     * other failure does and the pop-out stays shut rather than opening a
     * blank frame.
     */
    function openPopout(card, opener) {
        var id = card.getAttribute('data-encypher-card');
        var source = card.querySelector('iframe[data-encypher-frame]');
        if (!popout || !id || !source) {
            return;
        }
        if (!source.srcdoc) {
            build([id], false).then(function () {
                if (source.srcdoc) {
                    openPopout(card, opener);
                }
            });
            return;
        }

        var frame = popoutPart('iframe[data-encypher-popout-frame]');
        var heading = card.querySelector('h3');
        var title = popoutPart('.encypher-reader-popout__title');
        if (title && heading) {
            title.textContent = heading.textContent;
        }
        if (frame) {
            frame.setAttribute('title', heading ? heading.textContent : id);
            frame.srcdoc = source.srcdoc;
        }
        popoutOpener = opener;
        popout.setAttribute('data-encypher-popout-card', id);
        fillPopoutCauses(id);
        clearPopoutFailure();
        setPopoutWidth(false);
        // A native modal dialog, so the browser owns what a hand-rolled
        // overlay only claimed: the rest of the document goes inert, focus
        // cannot leave, the dialog is in the top layer above every admin
        // stacking context, and Escape is handled for us.
        popout.showModal();
        focusQuietly(popoutPart('.encypher-reader-popout__close'));
    }

    function closePopout() {
        if (popout && popout.open) {
            popout.close();
        }
    }

    /** Everything that has to happen however the dialog was closed. */
    function onPopoutClosed() {
        var frame = popoutPart('iframe[data-encypher-popout-frame]');
        if (frame) {
            // A closed dialog's frame keeps running. The preview is a whole
            // reader surface, so it is discarded rather than left ticking.
            frame.srcdoc = '';
        }
        popout.removeAttribute('data-encypher-popout-card');
        clearPopoutFailure();
        focusQuietly(popoutOpener);
        popoutOpener = null;
    }

    function clearPopoutFailure() {
        var note = popoutPart('.encypher-reader-popout__error');
        if (note && note.parentNode) {
            note.parentNode.removeChild(note);
        }
    }

    /**
     * Say that a rebuild failed where the publisher is looking.
     *
     * A failed cause build used to leave the dialog showing the previous
     * cause with the list set to the one that failed, which reads as the
     * answer to a question it is not the answer to. The note says what
     * happened and both lists go back to the cause actually on screen.
     */
    function markPopoutFailed(id, expired) {
        if (!popout || !popout.open || popout.getAttribute('data-encypher-popout-card') !== id) {
            return false;
        }
        var holder = popoutPart('.encypher-reader-popout__dialog') || popout;
        clearPopoutFailure();
        var note = document.createElement('p');
        note.className = 'encypher-reader-popout__error';
        note.setAttribute('role', 'status');
        note.textContent = expired
            ? (strings.previewExpired || 'Reload the page to build the previews.')
            : (strings.previewFailed || 'This preview could not be built.');
        holder.appendChild(note);
        return true;
    }

    /**
     * Replace the open pop-out's document when its card is rebuilt.
     *
     * Without this, changing a setting redrew every card on the screen and
     * left the one surface the publisher was actually reading showing the
     * answer from before the change.
     */
    function syncPopout(id, html) {
        if (!popout || !popout.open || popout.getAttribute('data-encypher-popout-card') !== id) {
            return;
        }
        clearPopoutFailure();
        var frame = popoutPart('iframe[data-encypher-popout-frame]');
        if (frame) {
            frame.srcdoc = html;
        }
        var mirror = popoutPart('.encypher-reader-popout__cause');
        var select = causeSelect(id);
        if (mirror && select) {
            mirror.value = select.value;
        }
    }

    function bindPopout() {
        if (!popout) {
            return;
        }
        Array.prototype.forEach.call(
            document.querySelectorAll('.encypher-reader-card__popout'),
            function (button) {
                button.addEventListener('click', function () {
                    var card = button.closest('.encypher-reader-card');
                    if (card) {
                        openPopout(card, button);
                    }
                });
            }
        );

        popout.addEventListener('close', onPopoutClosed);
        // A click that lands on the dialog element itself landed on its
        // backdrop: every part of the dialog's own content is a descendant.
        popout.addEventListener('click', function (event) {
            if (event.target === popout) {
                closePopout();
            }
        });

        var close = popoutPart('.encypher-reader-popout__close');
        if (close) {
            close.addEventListener('click', closePopout);
        }
        var width = popoutPart('.encypher-reader-popout__width');
        if (width) {
            width.addEventListener('click', function () {
                setPopoutWidth(!popout.classList.contains('encypher-reader-popout--phone'));
            });
        }
        var mirror = popoutPart('.encypher-reader-popout__cause');
        if (mirror) {
            mirror.addEventListener('change', function () {
                var id = popout.getAttribute('data-encypher-popout-card');
                var select = id ? causeSelect(id) : null;
                if (!select) {
                    return;
                }
                select.value = mirror.value;
                // The rebuild lands in the card and in this dialog, because a
                // build syncs whichever card the pop-out is showing.
                build([id], false);
            });
        }
    }

    function settingsPayload() {
        var payload = {};
        if (!form) {
            return payload;
        }
        Array.prototype.forEach.call(
            form.querySelectorAll('[data-encypher-reader-field]'),
            function (field) {
                var key = field.getAttribute('data-encypher-reader-field');
                if (field.type === 'checkbox') {
                    if (field.checked) {
                        payload[key] = '1';
                    }
                } else if (field.type === 'radio') {
                    if (field.checked) {
                        payload[key] = field.value;
                    }
                } else {
                    payload[key] = field.value;
                }
            }
        );
        return payload;
    }

    // -----------------------------------------------------------------------
    // Failure, and the way out of it
    // -----------------------------------------------------------------------

    function clearFailure(cardId) {
        frames(cardId).forEach(function (frame) {
            var card = frame.closest('.encypher-reader-card');
            if (!card) {
                return;
            }
            card.classList.remove('encypher-reader-card--failed');
            var note = card.querySelector('.encypher-reader-card__error');
            if (note && note.parentNode) {
                note.parentNode.removeChild(note);
            }
        });
    }

    /**
     * Say a preview could not be built, and offer another go.
     *
     * `expired` means the screen's security token is no longer accepted. There
     * is no endpoint that mints a fresh one without a token of its own, so the
     * only honest instruction is to reload, and a Retry button would do nothing
     * but fail again.
     */
    function markFailed(cardId, expired) {
        frames(cardId).forEach(function (frame) {
            var card = frame.closest('.encypher-reader-card');
            if (!card) {
                return;
            }
            card.classList.add('encypher-reader-card--failed');
            var note = card.querySelector('.encypher-reader-card__error');
            if (!note) {
                note = document.createElement('p');
                note.className = 'encypher-reader-card__error';
                note.setAttribute('role', 'status');
                card.appendChild(note);
            }
            while (note.firstChild) {
                note.removeChild(note.firstChild);
            }
            var text = document.createElement('span');
            text.textContent = expired
                ? (strings.previewExpired || 'Reload the page to build the previews.')
                : (strings.previewFailed || 'This preview could not be built.');
            note.appendChild(text);
            if (expired) {
                return;
            }
            var retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'button encypher-reader-card__retry';
            retry.textContent = strings.previewRetry || 'Retry';
            retry.addEventListener('click', function () {
                clearFailure(cardId);
                build([cardId], false);
            });
            note.appendChild(document.createTextNode(' '));
            note.appendChild(retry);
        });
    }

    // -----------------------------------------------------------------------
    // Building
    // -----------------------------------------------------------------------

    /**
     * Ask the server to build documents.
     *
     * Always for named cards: every frame on this screen ships empty, so there
     * is no "rebuild everything" that is worth doing. A settings change
     * rebuilds the cards that are already on screen, and an opening section
     * builds its own as they come into view.
     *
     * Every id this call asked for is accounted for. Ids the server did not
     * answer with, and every id when the call itself fails, are marked on their
     * cards with a Retry, because the alternative is a frame that stays blank
     * for the rest of the session: the observer releases a frame the first time
     * it comes into view, and nothing ever looks at it again.
     *
     * @param {string[]} ids      Card ids to build.
     * @param {boolean}  announce Say so in the status line.
     */
    function build(ids, announce) {
        if (!config.ajaxUrl || !ids || !ids.length) {
            return Promise.resolve(false);
        }
        var wanted = ids.slice();
        var generation = settingsGeneration;
        // Each card's own revision, taken when the request is sent. A card
        // can be rebuilt by a settings change and by a cause change at the
        // same time, and the answers can arrive in either order; whichever
        // was asked for last is the one the publisher is waiting for, and an
        // older answer, success or failure, is dropped before it touches a
        // frame, a cause list or an error note.
        var sent = {};
        wanted.forEach(function (id) {
            cardRevision[id] = (cardRevision[id] || 0) + 1;
            sent[id] = cardRevision[id];
        });
        var current = function (id) {
            return sent[id] === cardRevision[id];
        };
        if (announce) {
            setStatus(strings.updating || 'Updating previews');
        }
        var body = new URLSearchParams();
        body.set('action', config.action);
        body.set('nonce', config.nonce);
        var payload = settingsPayload();
        Object.keys(payload).forEach(function (key) {
            body.set('settings[' + key + ']', payload[key]);
        });
        wanted.forEach(function (id, index) {
            body.set('cards[' + index + ']', id);
            // A card that collapses several causes behind one reader headline
            // is built for the cause the publisher has selected on it.
            var cause = causeOf(id);
            if (cause) {
                body.set('causes[' + id + ']', cause);
            }
        });

        /** @return {boolean} Whether this failure was still worth reporting. */
        var failOne = function (id, expired) {
            if (!current(id)) {
                return false;
            }
            // A failure for the surface the publisher is reading belongs in
            // front of them, not only on the card behind the dialog.
            if (!markPopoutFailed(id, expired)) {
                markFailed(id, expired);
            }
            revertCause(id);
            return true;
        };

        var failAll = function (expired) {
            var reported = false;
            wanted.forEach(function (id) {
                reported = failOne(id, expired) || reported;
            });
            // The status line is one sentence for the whole screen. A build
            // every card has already moved past has nothing to tell the
            // publisher, so it says nothing rather than reporting a failure
            // against previews that are on screen and correct.
            if (reported) {
                setStatus(strings.failed || '');
            }
            return false;
        };

        return fetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (response) {
            return response.text().then(function (text) {
                return { status: response.status, text: text };
            });
        }).then(function (response) {
            // Core's admin-ajax nonce rejection is a bare -1 (some hosts use
            // 0). A capability or policy denial can also be 403.
            if (response.text.trim() === '-1' || response.text.trim() === '0') {
                return failAll(true);
            }
            var result = null;
            try {
                result = JSON.parse(response.text);
            } catch (error) {
                return failAll(false);
            }
            var errorCode = result && (result.code || (result.data && result.data.code));
            if (errorCode === 'rest_cookie_invalid_nonce' || errorCode === 'rest_invalid_nonce') {
                return failAll(true);
            }
            if (!result || !result.success || !result.data || !result.data.documents) {
                return failAll(false);
            }

            var documents = result.data.documents;
            var pinned = result.data.pinned || {};
            var filled = [];
            wanted.forEach(function (id) {
                if (!current(id)) {
                    // Another build for this card was asked for after this
                    // one. Its answer is the one that counts.
                    return;
                }
                if (!Object.prototype.hasOwnProperty.call(documents, id)) {
                    // The builder for this card is not available in this build,
                    // or the id went unanswered. Either way the frame would
                    // stay blank in silence.
                    failOne(id, false);
                    return;
                }
                clearFailure(id);
                filled.push(id);
                frames(id).forEach(function (frame) {
                    frame.setAttribute('inert', '');
                    frame.removeAttribute('data-encypher-deferred');
                    frame.srcdoc = documents[id];
                });
                frames(id).forEach(function (frame) {
                    var card = frame.closest('.encypher-reader-card');
                    var button = card && card.querySelector('.encypher-reader-card__interact');
                    if (button) button.textContent = strings.interact || 'Interact with this preview';
                });
                setPinnedNote(id, pinned[id]);
                shownCause[id] = causeOf(id);
                // A pop-out showing this card is showing the old answer now.
                syncPopout(id, documents[id]);
            });

            if (announce) {
                setStatus(strings.updated || '');
            }

            // The publisher changed a setting while this was in flight, so
            // these frames now show the old answer. Build them again under the
            // current form rather than leaving the screen disagreeing with it.
            if (filled.length && generation !== settingsGeneration) {
                build(filled, announce);
            }
            return true;
        }).catch(function () {
            return failAll(false);
        });
    }

    /**
     * Every frame that already holds a document.
     *
     * A settings change only has to redraw what the publisher can see. Frames
     * in a collapsed section hold nothing, and asking the server to build them
     * would undo the whole point of collapsing.
     */
    function builtCardIds() {
        var ids = [];
        Array.prototype.forEach.call(
            document.querySelectorAll('iframe[data-encypher-frame]:not([data-encypher-deferred])'),
            function (frame) {
                var id = frame.getAttribute('data-encypher-frame');
                if (id && ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            }
        );
        return ids;
    }

    function refresh() {
        var ids = builtCardIds();
        if (!ids.length) {
            setStatus(strings.updated || '');
            return;
        }
        build(ids, true);
    }

    /**
     * Cards arrive as the publisher reaches them.
     *
     * A collapsed panel is hidden, so its frames never intersect and are never
     * requested. Opening one lays them out, and the observer picks up exactly
     * the ones that come into view.
     */
    function bindDeferred() {
        var pending = document.querySelectorAll('iframe[data-encypher-deferred]');
        if (!pending.length) {
            return;
        }
        if (!window.IntersectionObserver) {
            // Without the observer nothing reports a frame coming into view,
            // so the open sections are built now and openSection() builds the
            // rest as the publisher opens them.
            build(openSectionCardIds(), false);
            return;
        }
        var queue = [];
        var timer = null;
        frameObserver = new window.IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) {
                    return;
                }
                frameObserver.unobserve(entry.target);
                queue.push(entry.target.getAttribute('data-encypher-frame'));
            });
            if (!queue.length) {
                return;
            }
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                var ids = queue.slice();
                queue = [];
                build(ids, false);
            }, 80);
        }, { rootMargin: '600px 0px' });
        Array.prototype.forEach.call(pending, function (frame) { frameObserver.observe(frame); });
    }

    // -----------------------------------------------------------------------
    // Sections
    // -----------------------------------------------------------------------

    function sections() {
        return Array.prototype.slice.call(document.querySelectorAll('[data-encypher-section]'));
    }

    function sectionKey(section) {
        return section.getAttribute('data-encypher-section');
    }

    function sectionToggle(section) {
        return section.querySelector('.encypher-reader-section__toggle');
    }

    function sectionPanel(section) {
        return section.querySelector('.encypher-reader-section__panel');
    }

    function isOpen(section) {
        var toggle = sectionToggle(section);
        return Boolean(toggle) && toggle.getAttribute('aria-expanded') === 'true';
    }

    function setOpen(section, open) {
        var toggle = sectionToggle(section);
        var panel = sectionPanel(section);
        if (toggle) {
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (panel) {
            panel.hidden = !open;
        }
    }

    /** Deferred card ids inside one section. */
    function deferredCardIds(section) {
        var ids = [];
        Array.prototype.forEach.call(
            section.querySelectorAll('iframe[data-encypher-deferred]'),
            function (frame) {
                var id = frame.getAttribute('data-encypher-frame');
                if (id && ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            }
        );
        return ids;
    }

    /** The card ids held by the sections that are open right now. */
    function openSectionCardIds() {
        var ids = [];
        sections().forEach(function (section) {
            if (!isOpen(section)) {
                return;
            }
            deferredCardIds(section).forEach(function (id) {
                if (ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            });
        });
        return ids;
    }

    /**
     * The sections this browser last had open, or null when it has no opinion.
     *
     * Storage can be unavailable (private mode, a locked-down profile) or hold
     * something another version wrote. Either way the screen falls back to the
     * server's default rather than failing.
     *
     * @return {string[]|null}
     */
    function storedSections() {
        if (!config.sectionStateKey) {
            return null;
        }
        try {
            var raw = window.localStorage.getItem(config.sectionStateKey);
            if (!raw) {
                return null;
            }
            var parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed.filter(function (key) { return typeof key === 'string'; }) : null;
        } catch (error) {
            return null;
        }
    }

    function storeSections(keys) {
        if (!config.sectionStateKey) {
            return;
        }
        try {
            window.localStorage.setItem(config.sectionStateKey, JSON.stringify(keys));
        } catch (error) { /* storage is a convenience here, never a dependency */ }
    }

    /**
     * Restore the publisher's own open sections, keep them restored, and build
     * a section's previews when it opens.
     *
     * The panels are a heading holding a button that owns the panel, the
     * pattern the WordPress admin uses for its own accordions, so the keyboard
     * and the accessibility tree both get a real control with a real expanded
     * state and the headings stay navigable.
     */
    function bindSections() {
        var panels = sections();
        if (!panels.length) {
            return;
        }
        var remembered = storedSections();
        if (remembered) {
            panels.forEach(function (section) {
                setOpen(section, remembered.indexOf(sectionKey(section)) !== -1);
            });
            // A screen with every panel shut says nothing about the reader
            // experience. Fall back to the one the server opened.
            if (!panels.some(isOpen)) {
                var fallback = panels.filter(function (section) {
                    return sectionKey(section) === config.defaultSection;
                })[0] || panels[0];
                setOpen(fallback, true);
            }
        }
        panels.forEach(function (section) {
            var toggle = sectionToggle(section);
            if (!toggle) {
                return;
            }
            toggle.addEventListener('click', function () {
                var open = !isOpen(section);
                setOpen(section, open);
                if (open && !frameObserver) {
                    // Nothing will report these frames coming into view.
                    build(deferredCardIds(section), false);
                }
                storeSections(panels.filter(isOpen).map(sectionKey));
            });
        });
    }

    function bindForm() {
        if (!form) {
            return;
        }
        form.addEventListener('change', function (event) {
            if (!event.target || !event.target.getAttribute('data-encypher-reader-field')) {
                return;
            }
            settingsGeneration += 1;
            window.clearTimeout(debounce);
            debounce = window.setTimeout(refresh, 300);
        });
        var chooser = document.getElementById('encypher-choose-logo');
        var logoField = document.getElementById('encypher-brand-logo-id');
        if (chooser && logoField && window.wp && window.wp.media) {
            chooser.addEventListener('click', function () {
                var picker = window.wp.media({ multiple: false, library: { type: 'image' } });
                picker.on('select', function () {
                    var selected = picker.state().get('selection').first();
                    if (selected) {
                        logoField.value = String(selected.id);
                        logoField.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
                picker.open();
            });
        }
    }

    window.addEventListener('message', function (event) {
        var data = event && event.data;
        if (!data || typeof data !== 'object') {
            return;
        }
        if (data.encypherPreviewEscape) {
            // A sandboxed frame's key events never reach this document, so a
            // publisher who has clicked into the preview cannot press Escape
            // out of it. The frame says so instead. The frame has an opaque
            // origin, so the only thing that identifies it is its own window:
            // a message from any other window is somebody else's.
            var frame = popout ? popout.querySelector('iframe[data-encypher-popout-frame]') : null;
            if (popout && popout.open && frame && event.source === frame.contentWindow) {
                closePopout();
            }
            return;
        }
        if (!data.encypherPreview) {
            return;
        }
        setStatus(strings.networkAttempt || '');
    });

    bindInteraction();
    bindCauses();
    bindWidth();
    bindPopout();
    // Sections first: the observer must see the panels the publisher left
    // open, not the one the server guessed at.
    bindSections();
    bindDeferred();
    bindForm();
}());
