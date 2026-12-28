<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ auth()->user()?->theme ?? 'dark' }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Baseline Chat') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Segoe+UI:wght@400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <style>
        :root {
            --nav-bg: light-dark(#e6e7f0, #292929);
            --nav-width: 68px;
            --content-bg: light-dark(#eef0f6, #1f1f1f);
            --surface: light-dark(#ffffff, #2d2d30);
            --surface-2: light-dark(#f1f1f7, #3e3e42);
            --border: light-dark(#d5d6e2, #464649);
            --accent: #6264a7;
            --accent-h: light-dark(#4f52b2, #7b7dd6);
            --accent-dim: rgba(98, 100, 167, .15);
            --text-1: light-dark(#1b1b28, #ffffff);
            --text-2: light-dark(#4a4a5e, #b4b4b4);
            --text-3: light-dark(#66667a, #8a8a8a);
            --online: light-dark(#4f8a10, #92c353);
            --danger: light-dark(#c62828, #f85149);
            --radius: 8px;
        }

        *, *::before, *::after { box-sizing: border-box; }

        html, body {
            height: 100%;
            margin: 0;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            background: var(--content-bg);
            color: var(--text-1);
            -webkit-font-smoothing: antialiased;
        }

        /* ── App shell ──────────────────────────── */
        .app-shell {
            display: flex;
            height: 100vh;
            overflow: hidden;
        }

        /* ── Left nav rail ──────────────────────── */
        .nav-rail {
            width: var(--nav-width);
            background: var(--nav-bg);
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 12px 0 16px;
            flex-shrink: 0;
            border-right: 1px solid var(--border);
            z-index: 100;
        }

        .nav-brand {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: var(--accent);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 1.1rem;
            color: #fff;
            margin-bottom: 20px;
            flex-shrink: 0;
        }

        .nav-items {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
            flex: 1;
            width: 100%;
            padding: 0 8px;
        }

        .nav-link {
            width: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 4px;
            padding: 10px 4px;
            border-radius: var(--radius);
            text-decoration: none;
            color: var(--text-2);
            font-size: .68rem;
            font-weight: 500;
            transition: background .15s, color .15s;
            position: relative;
            cursor: pointer;
            border: none;
            background: none;
        }

        .nav-link svg { flex-shrink: 0; }

        .nav-link:hover {
            background: light-dark(rgba(20,20,45,.06), rgba(255,255,255,.08));
            color: var(--text-1);
        }

        .nav-link.active {
            background: var(--accent-dim);
            color: var(--accent-h);
        }

        .nav-link.active::before {
            content: '';
            position: absolute;
            left: -8px;
            top: 50%;
            transform: translateY(-50%);
            width: 3px;
            height: 60%;
            background: var(--accent-h);
            border-radius: 0 3px 3px 0;
        }

        .nav-link.danger { color: var(--text-3); }

        .nav-link.danger:hover {
            background: rgba(248,81,73,.12);
            color: var(--danger);
        }

        .nav-spacer { flex: 1; }

        .nav-profile {
            position: relative;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--accent);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: .85rem;
            color: #fff;
            cursor: pointer;
            border: 2px solid transparent;
            transition: border-color .15s;
            margin-top: 8px;
        }

        .nav-profile:hover { border-color: var(--accent-h); }

        .nav-profile .presence {
            position: absolute;
            bottom: 0;
            right: 0;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: var(--online);
            border: 2px solid var(--nav-bg);
        }

        /* ── Main content ───────────────────────── */
        .main-content {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            background: var(--content-bg);
        }

        .topbar {
            height: 52px;
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            padding: 0 24px;
            gap: 16px;
            flex-shrink: 0;
        }

        .topbar-title {
            font-size: 1rem;
            font-weight: 700;
            color: var(--text-1);
            flex: 1;
        }

        .page-area {
            flex: 1;
            overflow-y: auto;
            overflow-x: hidden;
        }

        .page-area.no-pad {
            overflow: hidden;
            padding: 0;
            /* Allow child to fill 100% height */
            display: flex;
            flex-direction: column;
        }

        .page-area:not(.no-pad) { padding: 28px; }

        .page-area::-webkit-scrollbar { width: 5px; }
        .page-area::-webkit-scrollbar-track { background: transparent; }
        .page-area::-webkit-scrollbar-thumb {
            background: var(--border);
            border-radius: 4px;
        }

        /* ── Presence dots ──────────────────────── */
        .presence-dot {
            display: inline-block;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            border: 2px solid var(--surface);
            background: var(--text-3); /* default = offline grey */
            transition: background .4s;
        }

        .presence-dot.presence-online  { background: var(--online); }
        .presence-dot.presence-offline { background: var(--text-3); }

        /* Status dot in chat header */
        .status-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--text-3);
            transition: background .4s;
            vertical-align: middle;
            margin-right: 4px;
        }

        /* NOTE: color is controlled entirely by JS inline style.
           These classes only serve as online/offline state markers — no color override. */
        .status-dot.status-online  { /* color set by JS */ }
        .status-dot.status-offline { background: var(--text-3) !important; box-shadow: none !important; }

        /* ── WhatsApp message ticks ────────────────── */
        .tick { display: inline-block; vertical-align: middle; margin-left: 3px; flex-shrink: 0; }

        /* ── Message bubbles ────────────────────── */
        .msg-row { display: flex; align-items: flex-end; gap: 8px; margin: 2px 16px; position: relative; }
        /* msg-actions show/hide handled by JS (bubble-only hover) */
        /* First message of group gets normal top margin; continued messages collapse */
        .msg-continued { margin-top: 1px; }
        .msg-continued .msg-avatar { visibility: hidden; }
        .msg-mine  { flex-direction: row-reverse; }
        .msg-theirs { flex-direction: row; }

        /* Date separator */
        .date-separator {
            display: flex; align-items: center; justify-content: center;
            margin: 18px 16px 10px;
            position: relative;
        }
        .date-separator::before {
            content: ''; position: absolute; left: 0; right: 0; top: 50%;
            height: 1px; background: var(--border);
        }
        .date-separator-label {
            position: relative;
            background: var(--surface); /* same as messages-area bg */
            padding: 3px 12px;
            font-size: .72rem; font-weight: 600;
            color: var(--text-3);
            border-radius: 999px;
            border: 1px solid var(--border);
            letter-spacing: .03em;
        }

        /* Sender name above first bubble of a group */
        .msg-sender-name {
            font-size: .72rem; font-weight: 600;
            color: var(--accent-h);
            margin-bottom: 2px; padding: 0 4px;
        }

        .msg-avatar {
            width: 30px; height: 30px; border-radius: 50%;
            background: var(--accent); color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-size: .75rem; font-weight: 700; flex-shrink: 0;
        }
        .msg-avatar-hidden { visibility: hidden; }

        .msg-body-wrap { max-width: 65%; display: flex; flex-direction: column; position: relative; }
        .msg-mine .msg-body-wrap  { align-items: flex-end; }
        .msg-theirs .msg-body-wrap { align-items: flex-start; }

        .fwd-label {
            font-size: .7rem; color: var(--accent-h);
            display: flex; align-items: center; gap: 4px;
            margin-bottom: 2px; padding: 0 4px;
        }

        .msg-bubble {
            padding: 8px 12px;
            border-radius: 12px;
            font-size: .88rem;
            line-height: 1.45;
            word-break: break-word;
            position: relative;
        }
        .bubble-mine   { background: var(--accent); color: #fff; border-bottom-right-radius: 4px; }
        .bubble-theirs { color: var(--text-1); border-bottom-left-radius: 4px; }
        .bubble-deleted { background: transparent !important; border: 1px solid var(--border); color: var(--text-3) !important; font-style: italic; }

        .deleted-text { display: flex; align-items: center; gap: 5px; font-size: .82rem; }

        .msg-time-wrap {
            display: flex; align-items: center; gap: 3px;
            justify-content: flex-end;
            margin-top: 3px; padding: 0 2px;
        }
        .msg-time { font-size: .68rem; color: light-dark(rgba(20,20,45,.75), rgba(255,255,255,.6)); }
        .bubble-theirs .msg-time { color: var(--text-3); }

        /* ── Image & file bubbles ───────────────── */
        .msg-img-wrap { display: block; }
        .msg-image { max-width: 240px; max-height: 240px; border-radius: 8px; display: block; object-fit: cover; cursor: zoom-in; }

        .msg-file-wrap {
            display: flex; align-items: center; gap: 10px;
            padding: 8px 12px;
            background: light-dark(rgba(20,20,45,.04), rgba(0,0,0,.15));
            border-radius: 8px;
            text-decoration: none; color: inherit;
            min-width: min(180px, 100%);
        }
        .msg-file-icon { flex-shrink: 0; opacity: .8; }
        .msg-file-name { flex: 1; font-size: .82rem; word-break: break-all; }
        .msg-file-dl   { flex-shrink: 0; opacity: .7; }
        .msg-caption   { margin: 4px 0 0; font-size: .82rem; opacity: .85; }

        /* -- PDF file card variant -- */
        .msg-file-wrap--pdf { cursor: pointer; }
        .msg-file-wrap--pdf:hover { background: rgba(224,90,90,.18); }
        .msg-file-icon--pdf svg { stroke: light-dark(#c62828, #e05a5a); }
        .msg-file-preview-badge {
            flex-shrink: 0;
            font-size: .68rem; font-weight: 600; letter-spacing: .04em;
            color: light-dark(#c62828, #e05a5a);
            border: 1px solid rgba(224,90,90,.5);
            border-radius: 4px;
            padding: 1px 6px;
        }

        /* ── PDF Viewer Overlay ─────────────────────────────────────── */
        .pdf-overlay {
            position: fixed; inset: 0; z-index: 2000;
            background: #0d0d14;
            display: flex; flex-direction: column;
            opacity: 1; transition: opacity .16s ease;
        }
        .pdf-topbar {
            display: flex; align-items: center; gap: 12px;
            padding: 0 16px; height: 52px; flex-shrink: 0;
            background: #15151f;
            border-bottom: 1px solid rgba(255,255,255,.07);
        }
        .pdf-close {
            display: flex; align-items: center; justify-content: center;
            width: 36px; height: 36px; border-radius: 8px;
            background: transparent; border: none; cursor: pointer;
            color: #b0b0cc;
            transition: background .15s, color .15s;
        }
        .pdf-close:hover { background: rgba(255,255,255,.08); color: #fff; }
        .pdf-topbar-info {
            display: flex; align-items: center; gap: 8px;
            flex: 1; overflow: hidden;
        }
        .pdf-filename {
            font-size: .88rem; font-weight: 500; color: #e0e0f0;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .pdf-topbar-actions {
            display: flex; align-items: center; gap: 4px; flex-shrink: 0;
        }
        .pdf-action-btn {
            display: flex; align-items: center; justify-content: center;
            width: 36px; height: 36px; border-radius: 8px;
            background: transparent; border: none; cursor: pointer;
            color: #b0b0cc; text-decoration: none;
            transition: background .15s, color .15s;
        }
        .pdf-action-btn:hover { background: rgba(255,255,255,.08); color: #fff; }
        .pdf-body {
            flex: 1; position: relative; overflow: hidden;
        }
        .pdf-loading {
            position: absolute; inset: 0;
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            gap: 12px; color: #8080a0; font-size: .9rem;
        }
        .pdf-spinner {
            width: 36px; height: 36px;
            border: 3px solid rgba(255,255,255,.1);
            border-top-color: #e05a5a;
            border-radius: 50%;
            animation: pdfSpin .7s linear infinite;
        }
        @keyframes pdfSpin { to { transform: rotate(360deg); } }
        .pdf-frame {
            width: 100%; height: 100%;
            border: none;
            transition: opacity .2s ease;
        }

        /* -- Message actions hover menu -- */
        .msg-actions {
            display: flex; gap: 4px;
            position: absolute; top: -44px;
            opacity: 0; pointer-events: none;
            transition: opacity .15s;
            background: var(--bg-float, #161628);
            border: 1px solid var(--border-dim, rgba(255,255,255,.08));
            border-radius: 10px;
            padding: 4px 6px;
            z-index: 20;
            align-items: center;
            box-shadow: 0 4px 20px light-dark(rgba(20,20,45,.1), rgba(0,0,0,.35));
        }
        .msg-actions--mine   { right: 0; }
        .msg-actions--theirs { left: 0; }
        /* Hover trigger removed from here — handled by JS mouseenter/leave */

        .msg-action-btn {
            background: none; border: none; cursor: pointer;
            color: var(--text-secondary, #9090b0); padding: 4px 5px;
            border-radius: 6px; display: flex; align-items: center; justify-content: center;
            transition: color .12s, background .12s;
            font-size: 17px; line-height: 1;
        }
        .msg-action-btn:hover { color: var(--text-primary, #eeeef5); background: var(--bg-hover, #212138); }
        .msg-action-btn--delete:hover { color: var(--danger, #ff5f72); background: rgba(255,95,114,.12); }
        .msg-actions-sep { width: 1px; height: 18px; background: var(--border-dim, rgba(255,255,255,.08)); margin: 0 2px; flex-shrink: 0; }
        /* ── Teams-style attachment upload card ───── */
        .teams-upload-card {
            position: relative;
            display: flex; align-items: center; gap: 12px;
            margin: 8px 12px 4px;
            padding: 10px 12px 14px;
            background: var(--surface-2, #f3f2f1);
            border: 1px solid var(--border, #e1dfdd);
            border-radius: 8px;
            overflow: hidden;
            animation: tucFadeIn .18s ease;
        }
        @keyframes tucFadeIn {
            from { opacity: 0; transform: translateY(4px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .teams-upload-icon {
            flex-shrink: 0;
            width: 38px; height: 38px;
            display: flex; align-items: center; justify-content: center;
            background: var(--surface-3, #edebe9);
            border-radius: 6px;
            color: var(--text-2, #605e5c);
        }
        .teams-upload-info {
            flex: 1; min-width: 0;
            display: flex; flex-direction: column; gap: 2px;
        }
        .teams-upload-name {
            font-size: .875rem; font-weight: 600;
            color: var(--text-1, #323130);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .teams-upload-sub {
            font-size: .78rem; color: var(--text-3, #8a8886);
        }
        .teams-upload-remove {
            flex-shrink: 0;
            background: none; border: none;
            color: var(--text-3, #8a8886);
            cursor: pointer; padding: 4px;
            border-radius: 4px; display: flex;
            transition: color .15s, background .15s;
        }
        .teams-upload-remove:hover { color: var(--danger, #c4314b); background: rgba(196,49,75,.08); }
        /* progress bar sits at the very bottom of the card */
        .teams-upload-bar-wrap {
            position: absolute; bottom: 0; left: 0; right: 0;
            height: 3px; background: transparent;
        }
        .teams-upload-bar {
            height: 100%; width: 0%;
            background: #5b5fc7;
            border-radius: 0 2px 2px 0;
            transition: width .2s ease;
        }
        /* indeterminate shimmer when progress is unknown */
        .teams-upload-bar--indeterminate {
            width: 40% !important;
            animation: tucShimmer 1.4s ease-in-out infinite;
        }
        @keyframes tucShimmer {
            0%   { transform: translateX(-150%); }
            100% { transform: translateX(350%); }
        }
        /* done state — no bar shown */
        .teams-upload-card--done .teams-upload-bar-wrap { display: none; }

        /* ── File input hidden ──────────────────── */
        .file-input-hidden { display: none; }

        .attach-btn {
            cursor: pointer; color: var(--text-2);
            display: flex; align-items: center; padding: 0 8px;
            transition: color .15s;
            flex-shrink: 0;
        }
        .attach-btn:hover { color: var(--accent-h); }

        /* ── Draft preview label in sidebar ─────────── */
        .draft-label {
            color: light-dark(#c62828, #e05a5a);
            font-size: .7rem;
            font-weight: 600;
        }
        .draft-text {
            color: var(--text-2);
            font-size: .78rem;
        }
        .you-label {
            color: var(--text-2);
            font-size: .75rem;
            font-weight: 500;
        }

        /* ── Unread badge ───────────────────────── */
        .conv-bottom-row { display: flex; align-items: center; gap: 6px; }
        .conv-preview    { flex: 1; margin: 0; }

        .unread-badge {
            min-width: 20px; height: 20px; padding: 0 5px;
            border-radius: 999px;
            background: var(--accent);
            color: #fff;
            font-size: .65rem; font-weight: 700;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
        }

        /* ── Forward modal ──────────────────────── */
        .modal-backdrop {
            position: fixed; inset: 0;
            background: rgba(0,0,0,.6);
            display: flex; align-items: center; justify-content: center;
            z-index: 500;
        }
        .modal-box {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            width: 360px; max-height: 520px;
            display: flex; flex-direction: column;
            overflow: hidden;
        }
        .modal-header {
            display: flex; align-items: center; justify-content: space-between;
            padding: 16px 20px;
            border-bottom: 1px solid var(--border);
        }
        .modal-title { margin: 0; font-size: 1rem; font-weight: 700; }
        .modal-close {
            background: none; border: none; cursor: pointer;
            color: var(--text-2); padding: 4px;
            border-radius: 6px; transition: color .15s;
        }
        .modal-close:hover { color: var(--danger); }
        .modal-extra-text { padding: 10px 16px 0; }
        .modal-search { padding: 10px 16px 12px; border-bottom: 1px solid var(--border); }
        .modal-search-input {
            width: 100%; background: var(--surface-2);
            border: 1px solid var(--border); border-radius: 8px;
            color: var(--text-1); padding: 8px 12px;
            font-size: .88rem; outline: none;
        }
        .modal-search-input:focus { border-color: var(--accent); }
        .modal-list { flex: 1; overflow-y: auto; padding: 8px 0; }
        .modal-conv-item {
            width: 100%; display: flex; align-items: center; gap: 12px;
            padding: 10px 20px; background: none; border: none;
            cursor: pointer; color: var(--text-1);
            transition: background .15s;
        }
        .modal-conv-item:hover { background: var(--surface-2); }
        .modal-conv-avatar {
            width: 36px; height: 36px; border-radius: 50%;
            background: var(--accent); color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: .85rem; flex-shrink: 0;
        }
        .modal-conv-name { flex: 1; text-align: left; font-size: .9rem; }
        .modal-empty { padding: 24px; text-align: center; color: var(--text-3); }

        /* ── Pending nav badge ──────────────────── */
        .nav-request-link { margin-top: 8px; }

        .nav-request-icon-wrap {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .nav-request-badge {
            position: absolute;
            top: -6px;
            right: -8px;
            min-width: 18px;
            height: 18px;
            padding: 0 5px;
            border-radius: 999px;
            background: #ff4d6d;
            color: #fff;
            font-size: .62rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            line-height: 1;
            box-shadow: 0 0 0 2px var(--nav-bg);
        }

        /* ── Mobile top bar ─────────────────────── */
        .mobile-topbar {
            display: none;
            height: 56px;
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            align-items: center;
            justify-content: space-between;
            padding: 0 16px;
            flex-shrink: 0;
        }

        .mobile-topbar-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 700;
            font-size: 1rem;
        }

        .mobile-brand-dot {
            width: 28px;
            height: 28px;
            border-radius: 7px;
            background: var(--accent);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: .85rem;
        }

        /* ── Mobile bottom nav ──────────────────── */
        .mobile-bottomnav {
            display: none;
            height: calc(60px + env(safe-area-inset-bottom, 0px));
            padding-bottom: env(safe-area-inset-bottom, 0px);
            background: var(--surface);
            border-top: 1px solid var(--border);
            align-items: center;
            justify-content: space-around;
            flex-shrink: 0;
        }

        .mob-nav-btn {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 3px;
            padding: 6px 16px;
            border-radius: 8px;
            text-decoration: none;
            color: var(--text-2);
            font-size: .6rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .03em;
            transition: color .15s;
            background: none;
            border: none;
            cursor: pointer;
        }

        .mob-nav-btn.active { color: var(--accent-h); }
        .mob-nav-btn:hover { color: var(--text-1); }
        .mob-nav-btn.danger:hover { color: var(--danger); }

        /* ── Pending page ───────────────────────── */
        .pending-page {
            padding: 32px;
            width: 100%;
            height: 100%;
            overflow: auto;
        }

        .pending-page-header {
            display: flex;
            align-items: center;
            gap: 18px;
            margin-bottom: 28px;
        }

        .pending-page-icon {
            width: 58px;
            height: 58px;
            border-radius: 18px;
            background: rgba(98,100,167,.15);
            display: flex;
            align-items: center;
            justify-content: center;
            color: light-dark(#4f52b2, #7b7dd6);
        }

        .pending-page-title {
            margin: 0;
            font-size: 2rem;
            font-weight: 700;
            color: light-dark(#1b1b28, #fff);
        }

        .pending-page-subtitle {
            margin-top: 6px;
            color: light-dark(#66667a, #9090b0);
            font-size: .95rem;
        }

        .pending-grid { display: grid; gap: 18px; }

        .pending-card {
            background: light-dark(#ffffff, #252532);
            border: 1px solid light-dark(#dcdde8, #35354a);
            border-radius: 22px;
            padding: 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            transition: border-color .2s, transform .2s;
        }

        .pending-card:hover {
            border-color: #6264a7;
            transform: translateY(-2px);
        }

        .pending-card-left {
            display: flex;
            align-items: center;
            gap: 18px;
        }

        .pending-avatar {
            width: 68px;
            height: 68px;
            border-radius: 50%;
            background: #6264a7;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-size: 1.5rem;
            font-weight: 700;
        }

        .pending-user-name { font-size: 1.1rem; font-weight: 700; color: light-dark(#1b1b28, #fff); }
        .pending-user-email { margin-top: 4px; color: light-dark(#66667a, #9090b0); font-size: .92rem; }

        .pending-user-time {
            margin-top: 10px;
            display: flex;
            align-items: center;
            gap: 8px;
            color: light-dark(#66667a, #77779a);
            font-size: .85rem;
        }

        .pending-status-badge {
            background: rgba(255,166,0,.12);
            color: light-dark(#8f5600, #ffb347);
            padding: 10px 16px;
            border-radius: 999px;
            font-size: .85rem;
            font-weight: 600;
            border: 1px solid rgba(255,166,0,.2);
        }

        .pending-empty {
            height: 320px;
            border: 1px dashed light-dark(#dcdde8, #35354a);
            border-radius: 24px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            color: light-dark(#66667a, #9090b0);
        }

        /* ── Sent Requests sidebar banner ───────── */
        .sent-requests-banner {
            padding: 6px 12px;
            border-bottom: 1px solid var(--border);
        }

        .sent-requests-btn {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 12px;
            border-radius: var(--radius);
            background: rgba(98,100,167,.08);
            border: 1px solid rgba(98,100,167,.2);
            color: var(--text-2);
            font-size: .82rem;
            font-weight: 500;
            cursor: pointer;
            transition: background .15s, color .15s;
        }

        .sent-requests-btn:hover,
        .sent-requests-btn-active {
            background: rgba(98,100,167,.18);
            color: var(--accent-h);
            border-color: var(--accent);
        }

        .sent-req-left { display: flex; align-items: center; gap: 8px; }

        .sent-req-badge {
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            border-radius: 999px;
            background: var(--accent);
            color: #fff;
            font-size: .7rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        /* ── Active request item in sidebar ─────── */
        .request-toggle-active {
            background: var(--accent-dim) !important;
            color: var(--accent-h) !important;
        }

        /* ── Search action badges ───────────────── */
        .search-action-btn--open { background: var(--accent-dim); color: var(--accent-h); }
        .search-action-btn--accept { background: rgba(87,199,90,.15); color: light-dark(#1b7a3d, #57c75a); border-color: rgba(87,199,90,.3); }

        .search-status-badge {
            font-size: .75rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 999px;
            border: 1px solid;
        }

        .search-status-badge--pending {
            background: rgba(255,179,71,.1);
            color: light-dark(#8f5600, #ffb347);
            border-color: rgba(255,179,71,.3);
        }

        .search-clear-btn {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            cursor: pointer;
            color: var(--text-3);
            display: flex;
            align-items: center;
            padding: 2px;
            border-radius: 4px;
            transition: color .15s;
        }

        .search-clear-btn:hover { color: var(--text-1); }

        /* ── Profile dropdown — visibility is controlled by chat.css via .dropdown-open ── */
        /* Do NOT override it here; the .dropdown-open class in chat.css handles opacity/transform */

        /* ── Flash Toast ────────────────────────── */
        .flash-toast {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 11px 14px;
            border-radius: 10px;
            font-size: .875rem;
            font-weight: 500;
            margin-bottom: 14px;
            border: 1px solid;
            transition: opacity .28s ease, transform .28s ease;
        }

        .flash-toast-icon { flex-shrink: 0; }

        .flash-toast-msg  { flex: 1; }

        .flash-toast-close {
            flex-shrink: 0;
            background: none; border: none;
            cursor: pointer;
            color: inherit; opacity: .55;
            padding: 2px 4px;
            border-radius: 4px;
            line-height: 1;
            transition: opacity .15s;
            font-size: 1rem;
        }

        .flash-toast-close:hover { opacity: 1; }

        .flash-toast--success {
            background: rgba(87,199,90,.1);
            border-color: rgba(87,199,90,.4);
            color: light-dark(#1b7a3d, #57c75a);
        }

        /* ── Copy toast ─────────────────────────── */
        .copy-toast {
            position: fixed;
            bottom: 80px; left: 50%; transform: translateX(-50%) translateY(6px);
            background: light-dark(#ffffff, #2a2a3d); color: light-dark(#1b1b28, #e0e0f0);
            border: 1px solid light-dark(rgba(20,20,45,.1), rgba(255,255,255,.12));
            border-radius: 8px; padding: 7px 18px;
            font-size: .82rem; font-weight: 500;
            pointer-events: none; z-index: 9999;
            opacity: 0; transition: opacity .18s ease, transform .18s ease;
            box-shadow: 0 4px 16px light-dark(rgba(20,20,45,.12), rgba(0,0,0,.4));
        }
        .copy-toast--visible {
            opacity: 1; transform: translateX(-50%) translateY(0);
        }

        /* ── Load More Messages ─────────────────────────────────────────── */
        .load-more-sentinel {
            display: flex; align-items: center; justify-content: center;
            min-height: 8px; padding: 4px 0;
            pointer-events: none;
        }
        .load-more-spinner {
            display: flex; align-items: center; gap: 5px;
            padding: 8px 0 4px;
        }
        .lm-dot {
            width: 7px; height: 7px; border-radius: 50%;
            background: light-dark(rgba(20,20,45,.2), rgba(255,255,255,.25));
            animation: lmPulse 1.2s ease-in-out infinite;
        }
        .lm-dot:nth-child(1) { animation-delay: 0s; }
        .lm-dot:nth-child(2) { animation-delay: .2s; }
        .lm-dot:nth-child(3) { animation-delay: .4s; }
        @keyframes lmPulse {
            0%, 80%, 100% { transform: scale(.7); opacity: .4; }
            40%            { transform: scale(1);  opacity: 1;   }
        }

        /* ── Message Search (Find in Chat — Teams style) ───────────────── */
        .chat-header-search-btn {
            margin-left: auto;
            display: flex; align-items: center; justify-content: center;
            width: 34px; height: 34px; border-radius: 8px;
            background: transparent; border: none; cursor: pointer;
            color: light-dark(#66667a, #9090b0); flex-shrink: 0;
            transition: background .15s, color .15s;
        }
        .chat-header-search-btn:hover,
        .chat-header-search-btn[aria-expanded="true"] {
            background: light-dark(rgba(20,20,45,.06), rgba(255,255,255,.08)); color: light-dark(#1b1b28, #e0e0f0);
        }

        /* Side panel */
        .find-in-chat-panel {
            width: 0;
            flex-shrink: 0;
            background: light-dark(#ffffff, #13131e);
            border-left: 0px solid light-dark(rgba(20,20,45,.06), rgba(255,255,255,.07));
            display: flex;
            flex-direction: column;
            height: 100%;
            overflow: hidden;
            transition: width .22s cubic-bezier(.4,0,.2,1),
                        border-left-width .22s,
                        opacity .22s ease;
            opacity: 0;
            pointer-events: none;
        }
        .find-in-chat-panel.fic-panel--open {
            width: 320px;
            border-left-width: 1px;
            opacity: 1;
            pointer-events: auto;
        }
        @media (max-width: 700px) {
            .find-in-chat-panel.fic-panel--open {
                position: fixed; inset: 0; width: 100%; z-index: 200;
            }
        }

        /* Panel header */
        .fic-header {
            display: flex; align-items: center; justify-content: space-between;
            padding: 14px 16px 10px;
            border-bottom: 1px solid light-dark(rgba(20,20,45,.06), rgba(255,255,255,.07));
            flex-shrink: 0;
        }
        .fic-title {
            font-size: .95rem; font-weight: 600; color: light-dark(#1b1b28, #e0e0f0);
            white-space: nowrap;
        }
        .fic-close {
            display: flex; align-items: center; justify-content: center;
            width: 28px; height: 28px; border-radius: 6px;
            background: transparent; border: none; cursor: pointer;
            color: light-dark(#66667a, #8080a0); transition: background .15s, color .15s;
        }
        .fic-close:hover { background: light-dark(rgba(20,20,45,.06), rgba(255,255,255,.08)); color: light-dark(#1b1b28, #e0e0f0); }

        /* Search input */
        .fic-search-wrap {
            display: flex; align-items: center;
            margin: 10px 12px 8px;
            background: light-dark(rgba(20,20,45,.05), rgba(255,255,255,.06));
            border: 1px solid light-dark(rgba(20,20,45,.08), rgba(255,255,255,.1));
            border-radius: 8px;
            padding: 7px 10px;
            gap: 6px;
            flex-shrink: 0;
            transition: border-color .15s;
        }
        .fic-search-wrap:focus-within { border-color: light-dark(rgba(20,20,45,.2), rgba(255,255,255,.25)); }
        .fic-search-input {
            flex: 1; background: transparent; border: none; outline: none;
            color: light-dark(#1b1b28, #e0e0f0); font-size: .88rem; min-width: 0;
        }
        .fic-search-input::placeholder { color: light-dark(#66667a, #5050a0); }
        .fic-search-icon { flex-shrink: 0; color: light-dark(#66667a, #6060a0); }
        .fic-clear-btn {
            background: transparent; border: none; cursor: pointer;
            color: light-dark(#66667a, #6868a8); font-size: .8rem; font-weight: 500;
            padding: 0; flex-shrink: 0;
            transition: color .15s;
        }
        .fic-clear-btn:hover { color: light-dark(#1b1b28, #e0e0f0); }

        /* Body / results */
        .fic-body {
            flex: 1; overflow-y: auto; padding-bottom: 12px;
        }

        /* Empty state */
        .fic-empty-state {
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            padding: 40px 20px; gap: 8px; text-align: center;
        }
        .fic-empty-icon { opacity: .5; margin-bottom: 4px; }
        .fic-empty-title {
            font-size: .95rem; font-weight: 600; color: light-dark(#4a4a5e, #c0c0e0);
        }
        .fic-empty-sub {
            font-size: .8rem; color: light-dark(#66667a, #6060a0); margin: 0;
        }

        /* Month label */
        .fic-month-label {
            font-size: .74rem; font-weight: 600; color: light-dark(#66667a, #6060a0);
            text-transform: uppercase; letter-spacing: .06em;
            padding: 14px 14px 4px;
        }

        /* Result item */
        .fic-result-item {
            display: flex; gap: 10px; width: 100%;
            text-align: left; background: transparent; border: none;
            padding: 10px 14px; cursor: pointer;
            border-bottom: 1px solid light-dark(rgba(20,20,45,.03), rgba(255,255,255,.04));
            transition: background .12s;
        }
        .fic-result-item:last-child { border-bottom: none; }
        .fic-result-item:hover { background: light-dark(rgba(20,20,45,.04), rgba(255,255,255,.05)); }

        .fic-result-left { flex-shrink: 0; }
        .fic-result-avatar {
            position: relative;
            width: 34px; height: 34px; border-radius: 50%;
            background: light-dark(#e6e7f2, #2a2a4a);
            display: flex; align-items: center; justify-content: center;
            font-size: .82rem; font-weight: 600; color: light-dark(#4a4a5e, #a0a0d0);
            overflow: hidden;
        }
        .fic-result-avatar img {
            width: 100%; height: 100%; object-fit: cover; border-radius: 50%;
        }
        .fic-result-you-dot {
            position: absolute; bottom: 0; right: 0;
            width: 9px; height: 9px; border-radius: 50%;
            background: #23e07a;
            border: 1.5px solid light-dark(#ffffff, #13131e);
        }

        .fic-result-content { flex: 1; min-width: 0; }
        .fic-result-meta {
            display: flex; justify-content: space-between; align-items: baseline;
            margin-bottom: 3px;
        }
        .fic-result-sender {
            font-size: .8rem; font-weight: 600; color: light-dark(#4a4a5e, #b0b0d8);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .fic-result-date {
            font-size: .72rem; color: light-dark(#66667a, #5050a0); flex-shrink: 0; margin-left: 6px;
        }
        .fic-result-body {
            font-size: .83rem; color: light-dark(#66667a, #9090b8); margin: 0;
            word-break: break-word; white-space: pre-wrap;
            display: -webkit-box; -webkit-line-clamp: 3;
            -webkit-box-orient: vertical; overflow: hidden;
            line-height: 1.45;
        }
        .fic-mark {
            background: rgba(255,200,0,.22);
            color: light-dark(#8f5600, #ffe066); border-radius: 2px; padding: 0 1px;
        }

        /* Highlight animation when jumping to a message */
        .msg-search-highlight-bubble {
            animation: msgSearchPulse 2s ease forwards;
        }
        @keyframes msgSearchPulse {
            0%   { box-shadow: 0 0 0 0 rgba(255,200,0,.5); }
            30%  { box-shadow: 0 0 0 6px rgba(255,200,0,.3); }
            100% { box-shadow: 0 0 0 0 rgba(255,200,0,0); }
        }

        .flash-toast--error {
            background: rgba(224,91,91,.1);
            border-color: rgba(224,91,91,.4);
            color: light-dark(#c62828, #e05b5b);
        }

        /* ── Custom Confirm Modal ───────────────── */
        .confirm-backdrop {
            position: fixed; inset: 0;
            background: rgba(0,0,0,.6);
            display: flex; align-items: center; justify-content: center;
            z-index: 9999;
            animation: cfFadeIn .15s ease;
        }

        @keyframes cfFadeIn {
            from { opacity: 0; }
            to   { opacity: 1; }
        }

        .confirm-box {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 16px;
            width: calc(100vw - 32px); max-width: 380px;
            padding: 28px 24px 22px;
            box-shadow: 0 24px 60px light-dark(rgba(20,20,45,.15), rgba(0,0,0,.5));
            animation: cfSlideIn .2s cubic-bezier(.16,1,.3,1);
        }

        @keyframes cfSlideIn {
            from { opacity: 0; transform: translateY(-10px) scale(.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }

        .confirm-icon {
            width: 46px; height: 46px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            margin: 0 auto 16px;
        }

        .confirm-icon--danger  { background: rgba(224,91,91,.12); color: light-dark(#c62828, #e05b5b); border: 1px solid rgba(224,91,91,.25); }
        .confirm-icon--warning { background: rgba(255,181,71,.1);  color: light-dark(#8f5600, #ffb347); border: 1px solid rgba(255,181,71,.25); }
        .confirm-icon--info    { background: rgba(98,100,167,.12); color: light-dark(#4f52b2, #7b7dd6); border: 1px solid rgba(98,100,167,.25); }

        .confirm-title {
            font-size: 1rem; font-weight: 700;
            color: var(--text-1); text-align: center;
            margin-bottom: 8px;
        }

        .confirm-body {
            font-size: .85rem; color: var(--text-2);
            text-align: center; line-height: 1.6;
            margin-bottom: 22px;
        }

        .confirm-actions {
            display: flex; gap: 10px;
        }

        .confirm-btn {
            flex: 1; padding: 10px;
            border-radius: 8px;
            font-size: .875rem; font-weight: 700;
            border: none; cursor: pointer;
            transition: background .15s, transform .1s;
            font-family: inherit;
        }

        .confirm-btn:active { transform: scale(.97); }

        .confirm-btn--cancel {
            background: light-dark(rgba(20,20,45,.05), rgba(255,255,255,.06));
            border: 1px solid var(--border);
            color: var(--text-2);
        }

        .confirm-btn--cancel:hover { background: light-dark(rgba(20,20,45,.08), rgba(255,255,255,.1)); color: var(--text-1); }

        .confirm-btn--danger {
            background: #e05b5b; color: #fff;
        }

        .confirm-btn--danger:hover { background: #d44; }

        .confirm-btn--warning {
            background: #ffb347; color: #1a1000;
        }

        .confirm-btn--warning:hover { background: #ffc266; }

        .confirm-btn--primary {
            background: var(--accent); color: #fff;
        }

        .confirm-btn--primary:hover { background: var(--accent-h); }

        /* ── Responsive ─────────────────────────── */
        @media (max-width: 900px) {
            .nav-rail { display: none; }
            .topbar   { display: none; }
            .mobile-topbar   { display: flex; }
            /* Hide the app-shell mobile topbar on chat pages — chat has its own topbar */
            .main-content:has(.page-area.no-pad) .mobile-topbar { display: none; }
            body.is-chat-page .mobile-topbar { display: none; }
            .mobile-bottomnav { display: flex; }
            .page-area:not(.no-pad) { padding: 16px; }
            .pending-page { padding: 18px; }
            .pending-page-title { font-size: 1.4rem; }
            .pending-card { flex-direction: column; align-items: flex-start; }
            .pending-card-left { width: 100%; }
            .pending-status { width: 100%; }
            .pending-status-badge { width: 100%; display: flex; justify-content: center; }
            /* Confirm modal safe on mobile */
            .confirm-backdrop { padding: 16px; align-items: flex-end; }
            .confirm-box { border-radius: 20px; padding: 24px 20px 20px; }
            /* Admin tables scroll horizontally on mobile */
            .page-area table { display: block; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        }

        @media (max-width: 480px) {
            .page-area:not(.no-pad) { padding: 12px; }
            .confirm-box { padding: 20px 16px 18px; }
        }
    </style>
</head>

{{--
    IMPORTANT: data-user-id is read by chat.js to subscribe to the private
    user channel (user.{id}). Without this, realtime updates are silently
    disabled for that session.
--}}
<body @auth data-user-id="{{ auth()->id() }}" data-show-last-seen="{{ auth()->user()->show_last_seen === false ? 0 : 1 }}"
      data-user-status="{{ auth()->user()->status?->value }}"
      data-chat-url="{{ route('chat.index') }}"
      data-notify-icon="{{ asset('favicon.ico') }}" @endauth class="{{ request()->routeIs('chat.*') ? 'is-chat-page' : '' }}">
    <div class="app-shell">

        {{-- ══════════════ DESKTOP NAV RAIL ══════════════ --}}
        <aside class="nav-rail">

            <div class="nav-brand" aria-label="Baseline Chat">B</div>

            <nav class="nav-items" aria-label="Main navigation">
                @auth

                @if(auth()->user()->is_admin)
                <a href="{{ route('dashboard') }}"
                   wire:navigate
                   class="nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}"
                   title="Dashboard"
                   aria-label="Dashboard">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="7" rx="1.5" />
                        <rect x="14" y="3" width="7" height="7" rx="1.5" />
                        <rect x="3" y="14" width="7" height="7" rx="1.5" />
                        <rect x="14" y="14" width="7" height="7" rx="1.5" />
                    </svg>
                    Dashboard
                </a>

                <a href="{{ route('users.index') }}"
                   wire:navigate
                   class="nav-link {{ request()->routeIs('users.*') ? 'active' : '' }}"
                   title="Users"
                   aria-label="Users">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
                        <circle cx="9" cy="7" r="4" />
                        <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
                        <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                    </svg>
                    Users
                </a>

                <a href="{{ route('reports.index') }}"
                   wire:navigate
                   class="nav-link {{ request()->routeIs('reports.*') ? 'active' : '' }}"
                   title="Reports">
                    <span class="nav-request-icon-wrap">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>
                        <livewire:admin.report-count wire:key="count-nav-link" />
                    </span>
                    Reports
                </a>

                <a href="{{ route('activity.index') }}"
                   wire:navigate
                   class="nav-link {{ request()->routeIs('activity.*') ? 'active' : '' }}"
                   title="Admin activity">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/></svg>
                    Activity
                </a>
                @endif

                <a href="{{ route('chat.index') }}"
                   wire:navigate
                   class="nav-link {{ request()->routeIs('chat.*') ? 'active' : '' }}"
                   title="Chat"
                   aria-label="Chat">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                    </svg>
                    Chat
                </a>



                @endauth
            </nav>

            <div class="nav-spacer"></div>

            @auth
            <form method="POST" action="{{ route('logout') }}" style="width:100%;padding:0 8px;">
                @csrf
                <button type="submit" class="nav-link danger" style="width:100%" title="Logout">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                        <polyline points="16 17 21 12 16 7" />
                        <line x1="21" y1="12" x2="9" y2="12" />
                    </svg>
                    Logout
                </button>
            </form>

            <div class="nav-profile" title="{{ auth()->user()->name }}" aria-label="{{ auth()->user()->name }}"
                 id="navRailProfile">
                @if(auth()->user()->profile_image)
                    <img src="{{ Storage::url(auth()->user()->profile_image) }}"
                         alt="{{ auth()->user()->name }}"
                         id="navRailAvatarImg"
                         style="width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;">
                @else
                    <span id="navRailAvatarInitials" style="background:{{ \App\Helpers\AvatarColor::gradient(auth()->id()) }};width:100%;height:100%;display:flex;align-items:center;justify-content:center;border-radius:50%;">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
                @endif
                {{-- Self dot — always online while logged in --}}
                <span class="presence presence-online" aria-hidden="true"></span>
            </div>
            @endauth

        </aside>

        {{-- ══════════════ CONTENT COLUMN ══════════════ --}}
        <div class="main-content">

            {{-- Mobile top bar --}}
            <div class="mobile-topbar">
                <div class="mobile-topbar-brand">
                    <div class="mobile-brand-dot">B</div>
                    Baseline Chat
                </div>
            </div>

            {{-- Page slot --}}
            <div class="page-area {{ request()->routeIs('chat.*') ? 'no-pad' : '' }}">
                {{ $slot }}
            </div>

            {{-- Mobile bottom nav --}}
            <nav class="mobile-bottomnav" aria-label="Mobile navigation">
                @auth
                @if(auth()->user()->is_admin)
                <a href="{{ route('dashboard') }}"
                   wire:navigate
                   class="mob-nav-btn {{ request()->routeIs('dashboard') ? 'active' : '' }}">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="7" rx="1.5" />
                        <rect x="14" y="3" width="7" height="7" rx="1.5" />
                        <rect x="3" y="14" width="7" height="7" rx="1.5" />
                        <rect x="14" y="14" width="7" height="7" rx="1.5" />
                    </svg>
                    Dash
                </a>

                <a href="{{ route('users.index') }}"
                   wire:navigate
                   class="mob-nav-btn {{ request()->routeIs('users.*') ? 'active' : '' }}">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
                        <circle cx="9" cy="7" r="4" />
                    </svg>
                    Users
                </a>

                <a href="{{ route('reports.index') }}"
                   wire:navigate
                   class="mob-nav-btn {{ request()->routeIs('reports.*') ? 'active' : '' }}"
                   title="Reports">
                    <span class="nav-request-icon-wrap">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>
                        <livewire:admin.report-count wire:key="count-mob-nav-btn" />
                    </span>
                    Reports
                </a>
                @endif

                <a href="{{ route('chat.index') }}"
                   wire:navigate
                   class="mob-nav-btn {{ request()->routeIs('chat.*') ? 'active' : '' }}">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                    </svg>
                    Chat
                </a>

                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="mob-nav-btn danger">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                            <polyline points="16 17 21 12 16 7" />
                            <line x1="21" y1="12" x2="9" y2="12" />
                        </svg>
                        Logout
                    </button>
                </form>
                @endauth
            </nav>

        </div>
    </div>

    @livewireScripts

    {{-- ── Global flash toast (auto-hide + close btn) ──────────────── --}}
    <script>
    (function () {
        function dismissToast(el) {
            el.style.transition = 'opacity .28s ease, transform .28s ease';
            el.style.opacity    = '0';
            el.style.transform  = 'translateY(-6px)';
            setTimeout(function () { el.remove(); }, 300);
        }

        function initToasts() {
            document.querySelectorAll('.flash-toast:not([data-toast-init])').forEach(function (el) {
                el.setAttribute('data-toast-init', '1');

                // Auto-hide after 2 s
                var timer = setTimeout(function () { dismissToast(el); }, 2000);

                // ✕ close button
                var btn = el.querySelector('.flash-toast-close');
                if (btn) {
                    btn.addEventListener('click', function () {
                        clearTimeout(timer);
                        dismissToast(el);
                    });
                }
            });
        }

        // On hard page load
        document.addEventListener('DOMContentLoaded', initToasts);

        // After every Livewire component re-render (fires after DOM patch)
        document.addEventListener('livewire:init', function () {
            Livewire.hook('commit', function (_ref) {
                var succeed = _ref.succeed;
                succeed(function () {
                    // Two rAF frames = DOM is guaranteed painted
                    requestAnimationFrame(function () {
                        requestAnimationFrame(initToasts);
                    });
                });
            });
        });
    })();
    </script>
</body>
</html>
