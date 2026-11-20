'use strict';
// Sessions page: every Claude session the hooks saw in the last day, polled from api.php?a=sessions.
// Stands alone (app.js boots the board). Message text is model output: it is only ever set with textContent.

const list = document.getElementById('sessions');
const empty = list.querySelector('.sess-empty');
const errorLine = document.getElementById('sess-error');
const POLL_MS = 10000;
const STATES = { needs_you: 'Needs you', working: 'Working', finished: 'Finished' };

function el(tag, className, text) {
    const e = document.createElement(tag);
    if (className) e.className = className;
    if (text !== undefined) e.textContent = text;
    return e;
}

// MySQL 'YYYY-MM-DD HH:MM:SS' in the server's local time; the board and browser share one machine.
const parseTime = (s) => new Date(s.replace(' ', 'T'));

function since(s) {
    const min = Math.max(0, Math.floor((Date.now() - parseTime(s)) / 60000));
    return min < 60 ? `for ${min} min` : `for ${Math.floor(min / 60)} h ${min % 60} min`;
}

function label(r) {
    if (r.card) return `#${r.card.id} ${r.card.title} · ${r.card.project}`;
    return (r.cwd || '').split(/[\\/]/).filter(Boolean).pop() || r.session_id;
}

// Built once per session; render() only updates text, so a typed reply and an open <details> survive polls.
function buildRow(id) {
    const row = el('article', 'sess');
    row.dataset.session = id;
    const head = el('div', 'sess-head');
    head.append(el('span', 'sess-chip'), el('span', 'sess-label'), el('span', 'sess-since'));
    const msg = el('div', 'sess-msg');
    const more = el('button', 'sess-more', 'Show all');
    more.type = 'button';
    more.addEventListener('click', () => {
        more.textContent = msg.classList.toggle('sess-open') ? 'Show less' : 'Show all';
    });
    const turns = el('details', 'sess-turns');
    turns.append(el('summary', '', 'Last turns'), el('ol'));
    row.append(head, el('div', 'sess-meta'), el('p', 'sess-reason'), msg, more, turns, el('div', 'sess-reply'));
    return row;
}

// The reply box is made once, the first time the session has a desktop chat id, and never re-created.
function fillReply(row, chatId) {
    const box = row.querySelector('.sess-reply');
    if (row.dataset.chat === (chatId || '') && box.childElementCount) return;
    row.dataset.chat = chatId || '';
    if (!chatId) {
        box.replaceChildren(el('p', 'sess-note', 'Terminal session: open it in its terminal'));
        return;
    }
    if (box.querySelector('textarea.sess-text')) return;
    const text = el('textarea', 'sess-text');
    text.rows = 3;
    text.setAttribute('aria-label', 'Reply');
    text.placeholder = 'Your reply';
    const btn = el('button', 'primary', 'Copy & open chat');
    btn.type = 'button';
    btn.addEventListener('click', () => copyAndOpen(row));
    // Shown only for sessions whose pipe the hooks saw (update() sets hidden from can_send).
    const sendBtn = el('button', 'secondary sess-send', 'Send');
    sendBtn.type = 'button';
    sendBtn.hidden = true;
    sendBtn.addEventListener('click', () => send(row));
    const hint = el('p', 'sess-hint', 'Send is for plain answers. For approvals (push, deploy, live data) use Copy & open');
    hint.hidden = true;
    const status = el('p', 'sess-status');
    status.setAttribute('role', 'status');
    status.hidden = true;
    const note = el('p', 'sess-note');
    note.hidden = true;
    const fallback = el('textarea', 'sess-fallback');
    fallback.readOnly = true;
    fallback.rows = 3;
    fallback.setAttribute('aria-label', 'Text to copy');
    fallback.hidden = true;
    box.replaceChildren(text, btn, sendBtn, hint, status, note, fallback);
}

// Clipboard first, while the page still has focus, then the chat link (as the board does).
async function copyAndOpen(row) {
    const text = row.querySelector('.sess-text');
    const note = row.querySelector('.sess-reply .sess-note');
    const fallback = row.querySelector('.sess-fallback');
    if (text.value.trim() === '') {
        text.focus();
        return;
    }
    try {
        await navigator.clipboard.writeText(text.value);
        note.textContent = 'Copied. In the chat, press Ctrl+V, then Enter.';
        fallback.hidden = true;
    } catch {
        note.textContent = 'Copy this into the chat:';
        fallback.value = text.value;
        fallback.hidden = false;
    }
    note.hidden = false;
    window.location.href = 'claude://code/continue?session=' + encodeURIComponent(row.dataset.chat);
}

// A peer message straight into the session; it can't carry approvals, so the hint says so.
async function send(row) {
    const text = row.querySelector('.sess-text');
    const btn = row.querySelector('.sess-send');
    const status = row.querySelector('.sess-status');
    if (text.value.trim() === '') {
        text.focus();
        return;
    }
    btn.disabled = true;
    try {
        const res = await fetch('api.php', { method: 'POST',
            body: new URLSearchParams({ a: 'send', session_id: row.dataset.session, text: text.value }) });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data.error || res.statusText);
        text.value = '';
        status.textContent = 'Sent ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        status.classList.remove('sess-fail');
    } catch (e) {
        status.textContent = e.message || "Couldn't send. Use Copy & open.";
        status.classList.add('sess-fail');
    }
    status.hidden = false;
    btn.disabled = false;
}

const GITHUB = /^https:\/\/github\.com\//;

// Branch, PR and cost; each part only when it has a value. Rebuilt each poll: it holds no input.
function fillMeta(meta, r) {
    const parts = [];
    if (r.branch) parts.push(el('span', 'sess-branch', r.branch));
    if (r.pr) {
        const linked = GITHUB.test(r.pr.url || '');
        const pr = el(linked ? 'a' : 'span', 'sess-pr');
        if (linked) {
            pr.href = r.pr.url;
            pr.target = '_blank';
            pr.rel = 'noopener';
        }
        pr.append(`PR #${r.pr.number}`);
        if (r.pr.state) {
            const state = el('span', 'sess-pr-state', r.pr.state);
            state.dataset.state = r.pr.state;
            pr.append(' · ', state);
        }
        parts.push(pr);
    }
    if (r.cost_usd > 0 || r.cost_unpriced) {
        const cost = el('span', 'sess-cost', `≈ $${r.cost_usd.toFixed(2)}` + (r.cost_unpriced ? ' + unpriced models' : ''));
        cost.title = 'Estimate from token counts; your bill may differ';
        parts.push(cost);
    }
    meta.replaceChildren(...parts);
    meta.hidden = parts.length === 0;
}

function update(row, r) {
    row.dataset.state = r.state;
    row.querySelector('.sess-chip').textContent = STATES[r.state] || r.state;
    row.querySelector('.sess-label').textContent = label(r);
    row.querySelector('.sess-since').textContent = since(r.state_since);
    fillMeta(row.querySelector('.sess-meta'), r);
    const reason = row.querySelector('.sess-reason');
    reason.textContent = r.needs_reason || r.card?.status || '';
    reason.hidden = reason.textContent === '';

    const msg = row.querySelector('.sess-msg');
    const more = row.querySelector('.sess-more');
    msg.textContent = r.last_message || '';
    msg.hidden = !r.last_message;
    more.hidden = msg.hidden || (!msg.classList.contains('sess-open') && msg.scrollHeight <= msg.clientHeight + 1);

    const turns = row.querySelector('.sess-turns');
    turns.hidden = r.turns.length === 0;
    turns.querySelector('ol').replaceChildren(...r.turns.map((t) => {
        const li = el('li');
        const end = parseTime(t.ended_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        const words = (t.message || '(no message)').slice(0, 200);
        li.append(el('time', 'sess-time', end), document.createTextNode(' ' + words));
        return li;
    }));
    fillReply(row, r.chat_id);
    const sendBtn = row.querySelector('.sess-send');
    if (sendBtn) sendBtn.hidden = row.querySelector('.sess-hint').hidden = !r.can_send;
}

function render(rows) {
    const seen = new Set();
    const focused = document.activeElement;
    const sel = focused?.tagName === 'TEXTAREA' ? [focused.selectionStart, focused.selectionEnd] : null;
    rows.forEach((r, i) => {
        seen.add(r.session_id);
        const row = list.querySelector(`.sess[data-session="${CSS.escape(r.session_id)}"]`) || buildRow(r.session_id);
        const at = list.children[i + 1]; // +1: the empty-state line comes first
        if (at !== row) list.insertBefore(row, at || null); // move only rows out of order, so focus is rarely touched
        update(row, r);
    });
    for (const row of list.querySelectorAll('.sess')) {
        // A session gone from the list leaves, unless a reply is half typed in it.
        if (!seen.has(row.dataset.session) && !row.querySelector('.sess-text')?.value.trim()) row.remove();
    }
    if (focused && focused !== document.activeElement && focused.isConnected) {
        focused.focus({ preventScroll: true });
        if (sel) focused.setSelectionRange(...sel);
    }
    empty.hidden = list.querySelector('.sess') !== null;
}

let timer = null;
let seq = 0;

async function poll() {
    clearTimeout(timer);
    const my = ++seq;
    try {
        const res = await fetch('api.php?a=sessions', { cache: 'no-store' });
        const data = await res.json();
        if (!res.ok || !Array.isArray(data.sessions)) throw new Error(data.error || res.statusText);
        if (my === seq) render(data.sessions);
        errorLine.hidden = true;
    } catch {
        if (my === seq) errorLine.hidden = false;
    }
    if (my === seq && document.visibilityState === 'visible') timer = setTimeout(poll, POLL_MS);
}

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') poll();
    else clearTimeout(timer);
});
poll();
