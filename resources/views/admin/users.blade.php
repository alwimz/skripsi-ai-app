<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Owner Console · SkripsiLab AI Admin</title>
    <link rel="icon" type="image/png" sizes="512x512" href="/images/logo.png?v=3">
    <link rel="shortcut icon" href="/favicon.ico?v=3">
    <link rel="apple-touch-icon" href="/images/logo.png?v=3">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #070b14;
            --surface: #0f172a;
            --card: rgba(15, 23, 42, 0.82);
            --border: rgba(148, 163, 184, 0.14);
            --border-strong: rgba(99, 102, 241, 0.42);
            --primary: #6366f1;
            --primary-soft: rgba(99, 102, 241, 0.16);
            --text: #f8fafc;
            --muted: #94a3b8;
            --green: #10b981;
            --amber: #f59e0b;
            --red: #ef4444;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg);
            background-image:
                radial-gradient(at 0% 0%, rgba(99, 102, 241, 0.14) 0px, transparent 48%),
                radial-gradient(at 100% 0%, rgba(14, 165, 233, 0.10) 0px, transparent 48%);
            color: var(--text);
            min-height: 100vh;
            padding: 20px 18px 60px;
        }
        .container { max-width: 1280px; margin: 0 auto; }

        /* Topbar */
        .admin-header {
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 14px;
            padding: 16px 20px; border-radius: 18px;
            background: rgba(15, 23, 42, 0.78);
            border: 1px solid var(--border);
            backdrop-filter: blur(12px);
            margin-bottom: 20px;
        }
        .brand-box { display: flex; align-items: center; gap: 12px; }
        .brand-icon {
            width: 42px; height: 42px; border-radius: 12px;
            background: linear-gradient(135deg, #4f46e5 0%, #2563eb 100%);
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 6px 16px rgba(79, 70, 229, 0.35);
            flex-shrink: 0;
        }
        .brand-title { font-size: 17px; font-weight: 800; letter-spacing: -0.02em; display: flex; align-items: center; gap: 8px; }
        .badge-admin {
            font-size: 10px; font-weight: 700; padding: 3px 8px; border-radius: 999px;
            background: rgba(99, 102, 241, 0.2); color: #a5b4fc; border: 1px solid rgba(99, 102, 241, 0.4);
            text-transform: uppercase; letter-spacing: 0.05em;
        }
        .brand-sub { font-size: 12.5px; color: var(--muted); margin-top: 2px; }
        .header-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .btn-action {
            display: inline-flex; align-items: center; gap: 7px;
            padding: 8px 14px; border-radius: 10px; font-size: 12.5px; font-weight: 600;
            cursor: pointer; text-decoration: none; transition: all 0.15s;
            border: 1px solid var(--border); background: rgba(30, 41, 59, 0.7); color: var(--text);
            font-family: inherit;
        }
        .btn-action:hover { background: rgba(51, 65, 85, 0.9); border-color: var(--border-strong); }
        .btn-danger { background: rgba(239, 68, 68, 0.14); border-color: rgba(239, 68, 68, 0.32); color: #fca5a5; }
        .btn-danger:hover { background: rgba(239, 68, 68, 0.28); color: #ffffff; border-color: #ef4444; }

        /* Flash Banner */
        .flash-banner {
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            padding: 12px 16px; border-radius: 12px; font-size: 13px; font-weight: 600;
            margin-bottom: 18px;
        }
        .flash-success { background: rgba(16, 185, 129, 0.14); border: 1px solid rgba(16, 185, 129, 0.35); color: #6ee7b7; }
        .flash-info { background: rgba(56, 189, 248, 0.14); border: 1px solid rgba(56, 189, 248, 0.35); color: #7dd3fc; }
        .flash-error { background: rgba(239, 68, 68, 0.14); border: 1px solid rgba(239, 68, 68, 0.35); color: #fca5a5; }

        /* KPI Strip */
        .metric-grid {
            display: grid; grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 12px; margin-bottom: 22px;
        }
        .metric-card {
            background: var(--card); border: 1px solid var(--border);
            border-radius: 14px; padding: 15px 16px; position: relative; overflow: hidden;
            transition: transform 0.16s, border-color 0.16s;
        }
        .metric-card:hover { transform: translateY(-2px); border-color: var(--border-strong); }
        .metric-card::before {
            content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
            background: linear-gradient(90deg, #6366f1, #38bdf8);
        }
        .metric-card.today::before { background: linear-gradient(90deg, #10b981, #34d399); }
        .metric-card.paid::before { background: linear-gradient(90deg, #8b5cf6, #ec4899); }
        .metric-card.projects::before { background: linear-gradient(90deg, #f59e0b, #fbbf24); }
        .metric-card.revenue::before { background: linear-gradient(90deg, #10b981, #f59e0b); }
        .metric-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); margin-bottom: 6px; }
        .metric-value { font-size: 24px; font-weight: 800; letter-spacing: -0.025em; color: #fff; line-height: 1.15; }
        .metric-desc { font-size: 11px; color: #64748b; margin-top: 4px; }

        /* Tab Nav Bar */
        .admin-nav-bar {
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 12px; margin-bottom: 16px;
        }
        .admin-tabs {
            display: inline-flex; flex-wrap: wrap; gap: 6px; padding: 5px;
            background: rgba(15, 23, 42, 0.85); border: 1px solid var(--border); border-radius: 14px;
        }
        .admin-tab-btn {
            display: inline-flex; align-items: center; gap: 7px;
            padding: 8px 14px; border-radius: 10px; border: none;
            background: transparent; color: var(--muted);
            font-size: 13px; font-weight: 600; cursor: pointer; font-family: inherit;
            transition: all 0.15s;
        }
        .admin-tab-btn:hover { color: #fff; background: rgba(255, 255, 255, 0.05); }
        .admin-tab-btn.active { background: #4f46e5; color: #fff; box-shadow: 0 4px 12px rgba(79, 70, 229, 0.35); }
        .tab-pill {
            font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: 999px;
            background: rgba(255, 255, 255, 0.14); color: inherit;
        }
        .tab-pill.warn { background: rgba(245, 158, 11, 0.25); color: #fde68a; }

        .admin-panel { display: none; }
        .admin-panel.active { display: block; }

        /* Toolbar inside Users Tab */
        .panel-toolbar {
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 10px; margin-bottom: 14px;
        }
        .filter-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .filter-chip {
            padding: 6px 12px; border-radius: 999px; border: 1px solid var(--border);
            background: rgba(15, 23, 42, 0.7); color: #cbd5e1;
            font-size: 12px; font-weight: 600; cursor: pointer; font-family: inherit; transition: all 0.14s;
        }
        .filter-chip.active { background: rgba(99, 102, 241, 0.22); border-color: #818cf8; color: #e0e7ff; }
        .search-box {
            display: flex; align-items: center; gap: 8px;
            background: rgba(15, 23, 42, 0.8); border: 1px solid var(--border);
            border-radius: 10px; padding: 7px 12px; width: 100%; max-width: 320px;
        }
        .search-box:focus-within { border-color: #6366f1; }
        .search-input {
            background: transparent; border: none; color: #fff;
            font-size: 13px; font-family: inherit; outline: none; width: 100%;
        }

        /* Table Card */
        .table-card {
            background: var(--card); border: 1px solid var(--border);
            border-radius: 16px; overflow: hidden; box-shadow: 0 14px 30px rgba(0, 0, 0, 0.25);
        }
        .table-wrap { width: 100%; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; text-align: left; }
        thead { background: rgba(15, 23, 42, 0.96); border-bottom: 1px solid var(--border); }
        th {
            padding: 13px 14px; font-size: 11px; font-weight: 700;
            text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); white-space: nowrap;
        }
        tbody tr { border-bottom: 1px solid rgba(255, 255, 255, 0.045); transition: background 0.12s; }
        tbody tr:hover { background: rgba(255, 255, 255, 0.03); }
        td { padding: 13px 14px; color: #cbd5e1; vertical-align: middle; }

        .user-cell { display: flex; align-items: center; gap: 10px; min-width: 215px; }
        .user-avatar {
            width: 34px; height: 34px; border-radius: 10px;
            background: linear-gradient(135deg, #3b82f6 0%, #8b5cf6 100%);
            display: flex; align-items: center; justify-content: center;
            font-size: 12.5px; font-weight: 700; color: #fff; flex-shrink: 0;
        }
        .user-name { font-weight: 700; color: #f8fafc; font-size: 13.5px; }
        .user-sub { font-size: 11.5px; color: #94a3b8; font-family: monospace; word-break: break-all; }
        .user-meta { font-size: 11px; color: #64748b; margin-top: 2px; }

        /* Feature Quota Mini Pills */
        .quota-pills-wrap { display: flex; flex-wrap: wrap; gap: 5px; max-width: 280px; }
        .q-pill {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 3px 7px; border-radius: 7px; font-size: 11px; font-weight: 600;
            border: 1px solid rgba(148, 163, 184, 0.2); background: rgba(30, 41, 59, 0.7); color: #cbd5e1;
            white-space: nowrap;
        }
        .q-pill.ok { border-color: rgba(16, 185, 129, 0.35); background: rgba(16, 185, 129, 0.13); color: #6ee7b7; }
        .q-pill.zero { border-color: rgba(248, 113, 113, 0.3); background: rgba(239, 68, 68, 0.12); color: #fca5a5; }
        .q-pill.inf { border-color: rgba(129, 140, 248, 0.4); background: rgba(99, 102, 241, 0.18); color: #c7d2fe; }
        .btn-detail-quota {
            margin-top: 6px; display: inline-flex; align-items: center; gap: 4px;
            padding: 4px 9px; border-radius: 7px; font-size: 11px; font-weight: 600;
            border: 1px solid rgba(56, 189, 248, 0.35); background: rgba(14, 165, 233, 0.12); color: #7dd3fc;
            cursor: pointer; font-family: inherit;
        }
        .btn-detail-quota:hover { background: rgba(14, 165, 233, 0.24); color: #e0f2fe; }

        .badge-projects {
            display: inline-flex; align-items: center; gap: 4px; font-weight: 700; font-size: 12px;
            padding: 3px 9px; border-radius: 999px;
            background: rgba(245, 158, 11, 0.15); color: #fcd34d; border: 1px solid rgba(245, 158, 11, 0.3);
            white-space: nowrap;
        }
        .badge-unlocked {
            display: inline-flex; align-items: center; gap: 4px; font-weight: 700; font-size: 11px;
            padding: 3px 8px; border-radius: 999px;
            background: rgba(16, 185, 129, 0.16); color: #6ee7b7; border: 1px solid rgba(16, 185, 129, 0.35);
            white-space: nowrap;
        }
        .badge-locked {
            display: inline-flex; align-items: center; gap: 4px; font-weight: 600; font-size: 11px;
            padding: 3px 8px; border-radius: 999px;
            background: rgba(148, 163, 184, 0.14); color: #94a3b8; border: 1px solid rgba(148, 163, 184, 0.25);
            white-space: nowrap;
        }
        .empty-state { padding: 48px 20px; text-align: center; color: #64748b; }

        /* Quota Detail Modal */
        .admin-modal-bg {
            position: fixed; inset: 0; background: rgba(2, 6, 23, 0.72); backdrop-filter: blur(5px);
            z-index: 999; display: none; align-items: center; justify-content: center; padding: 16px;
        }
        .admin-modal-bg.open { display: flex; }
        .admin-modal-card {
            width: 100%; max-width: 520px; background: #0f172a;
            border: 1px solid rgba(148, 163, 184, 0.22); border-radius: 18px;
            overflow: hidden; box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
        }
        .quota-bar-track { height: 6px; border-radius: 999px; background: rgba(148, 163, 184, 0.16); overflow: hidden; margin-top: 6px; }
        .quota-bar-fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #6366f1, #38bdf8); }

        @media (max-width: 1100px) { .metric-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @media (max-width: 640px) {
            body { padding: 12px 10px 44px; }
            .metric-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .metric-value { font-size: 20px; }
            .search-box { max-width: 100%; }
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- Header -->
        <header class="admin-header">
            <div class="brand-box">
                <div class="brand-icon">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 2L2 7l10 5 10-5-10-5z"></path>
                        <path d="M2 17l10 5 10-5"></path>
                        <path d="M2 12l10 5 10-5"></path>
                    </svg>
                </div>
                <div>
                    <div class="brand-title">
                        SkripsiLab AI <span class="badge-admin">OWNER CONSOLE</span>
                    </div>
                    <div class="brand-sub">Monitoring Pengguna, Kuota Fitur AI, Proyek Skripsi &amp; Pendapatan</div>
                </div>
            </div>
            <div class="header-actions">
                <a href="{{ route('admin.dashboard') }}" class="btn-action">↻ Refresh</a>
                <a href="{{ route('home') }}" class="btn-action" target="_blank">Web Utama ↗</a>
                <form action="{{ route('admin.logout') }}" method="POST" style="margin: 0;">
                    @csrf
                    <button type="submit" class="btn-action btn-danger">Kunci Sesi</button>
                </form>
            </div>
        </header>

        @if(session('success'))
            <div class="flash-banner flash-success"><span>✓ {{ session('success') }}</span></div>
        @endif
        @if(session('info'))
            <div class="flash-banner flash-info"><span>ℹ {{ session('info') }}</span></div>
        @endif
        @if(session('error'))
            <div class="flash-banner flash-error"><span>⚠ {{ session('error') }}</span></div>
        @endif

        <!-- Compact 6-Card KPI Strip -->
        <div class="metric-grid">
            <div class="metric-card">
                <div class="metric-label">Total Pengguna</div>
                <div class="metric-value">{{ number_format($totalUsers, 0, ',', '.') }}</div>
                <div class="metric-desc">Bulan ini: +{{ number_format($usersThisMonth, 0, ',', '.') }}</div>
            </div>
            <div class="metric-card today">
                <div class="metric-label">Daftar Hari Ini</div>
                <div class="metric-value" style="color:#34d399;">+{{ number_format($usersToday, 0, ',', '.') }}</div>
                <div class="metric-desc">7 hari terakhir: {{ number_format($usersThisWeek, 0, ',', '.') }}</div>
            </div>
            <div class="metric-card paid">
                <div class="metric-label">Paket Aktif</div>
                <div class="metric-value" style="color:#c084fc;">{{ number_format($paidUsersCount ?? 0, 0, ',', '.') }}</div>
                <div class="metric-desc">User Starter / Hemat / Unlimited</div>
            </div>
            <div class="metric-card projects">
                <div class="metric-label">Total Proyek</div>
                <div class="metric-value" style="color:#fbbf24;">{{ number_format($totalProjects, 0, ',', '.') }}</div>
                <div class="metric-desc">Naskah proposal &amp; skripsi</div>
            </div>
            <div class="metric-card revenue" style="grid-column: span 2;">
                <div class="metric-label">Total Pendapatan Terkonfirmasi</div>
                <div class="metric-value" style="color:#34d399;">Rp {{ number_format($totalRevenue ?? 0, 0, ',', '.') }}</div>
                <div class="metric-desc">{{ $completedTxCount ?? 0 }} transaksi selesai · {{ $pendingWithdrawalsCount ?? 0 }} pencairan menunggu</div>
            </div>
        </div>

        <!-- 4-Tab Navigation Bar -->
        <div class="admin-nav-bar">
            <div class="admin-tabs" role="tablist" aria-label="Menu Admin">
                <button type="button" class="admin-tab-btn active" id="admin-tab-users" onclick="switchAdminTab('users', this)">
                    <span>Pengguna &amp; Kuota</span>
                    <span class="tab-pill">{{ count($users) }}</span>
                </button>
                <button type="button" class="admin-tab-btn" id="admin-tab-projects" onclick="switchAdminTab('projects', this)">
                    <span>Proyek Skripsi</span>
                    <span class="tab-pill">{{ isset($projects) ? count($projects) : 0 }}</span>
                </button>
                <button type="button" class="admin-tab-btn" id="admin-tab-transactions" onclick="switchAdminTab('transactions', this)">
                    <span>Transaksi</span>
                    <span class="tab-pill">{{ isset($transactions) ? count($transactions) : 0 }}</span>
                </button>
                <button type="button" class="admin-tab-btn" id="admin-tab-withdrawals" onclick="switchAdminTab('withdrawals', this)">
                    <span>Pencairan Referral</span>
                    <span class="tab-pill {{ ($pendingWithdrawalsCount ?? 0) > 0 ? 'warn' : '' }}">{{ isset($withdrawals) ? count($withdrawals) : 0 }}</span>
                </button>
            </div>

            <form action="{{ route('admin.dashboard') }}" method="GET" class="search-box">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="2">
                    <circle cx="11" cy="11" r="8"></circle>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
                <input type="text" name="q" class="search-input" value="{{ $q ?? '' }}" placeholder="Cari nama, email, atau judul proyek..." autocomplete="off">
                @if(!empty($q))
                    <a href="{{ route('admin.dashboard') }}" style="color:#94a3b8; text-decoration:none; font-size:15px;" title="Reset">&times;</a>
                @endif
            </form>
        </div>

        <!-- ======================================================= -->
        <!-- TAB 1: PENGGUNA & SISA KUOTA SEMUA FITUR AI             -->
        <!-- ======================================================= -->
        <section id="admin-panel-users" class="admin-panel active">
            <div class="panel-toolbar">
                <div class="filter-chips">
                    <button type="button" class="filter-chip active" onclick="filterAdminUsers('all', this)">Semua ({{ count($users) }})</button>
                    <button type="button" class="filter-chip" onclick="filterAdminUsers('paid', this)">Berbayar / Aktif</button>
                    <button type="button" class="filter-chip" onclick="filterAdminUsers('free', this)">Free</button>
                </div>
                <span style="font-size:12px; color:#64748b;">Klik <strong>Detail Kuota</strong> pada baris user untuk melihat seluruh 7 kuota fitur AI &amp; unduhan.</span>
            </div>

            <div class="table-card">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th style="width: 44px; text-align: center;">#</th>
                                <th>Pengguna</th>
                                <th>Tier &amp; Kuota Naskah</th>
                                <th>Sisa Kuota Fitur AI</th>
                                <th style="text-align: center;">Proyek</th>
                                <th>Terdaftar</th>
                                <th style="text-align: right;">Kelola Paket</th>
                            </tr>
                        </thead>
                        <tbody id="admin-users-tbody">
                            @forelse($users as $index => $u)
                                @php
                                    $initials = strtoupper(substr(trim($u->name ?: 'M'), 0, 1));
                                    $snap = $u->quota_snapshot ?? [];
                                    $uPlan = $u->plan_code ?? 'free';
                                    $effPlan = $snap['effective_plan'] ?? $uPlan;
                                    $isPaidRow = !empty($snap['is_paid_active']);
                                    $uTools = $snap['tools'] ?? [];
                                    $quickKeys = ['paraphrase', 'plagiarism', 'ppt', 'defense', 'stats_analyze'];
                                    $modalPayload = [
                                        'name' => $u->name,
                                        'email' => $u->email,
                                        'plan' => strtoupper($effPlan) . (!empty($snap['is_expired']) ? ' (EXPIRED)' : ''),
                                        'expires' => $snap['expires_label'] ?? null,
                                        'is_unlimited' => !empty($snap['is_unlimited']),
                                        'project_remaining' => $snap['project_remaining'] ?? 0,
                                        'project_used' => $snap['project_used'] ?? 0,
                                        'project_limit' => $snap['project_limit'] ?? 0,
                                        'free_project_used' => $snap['free_project_used'] ?? 0,
                                        'ref_bonus_slots' => $snap['ref_bonus_slots'] ?? 0,
                                        'free_downloads' => $snap['free_downloads'] ?? [],
                                        'tools' => array_values($uTools),
                                    ];
                                @endphp
                                <tr data-tier="{{ $isPaidRow ? 'paid' : 'free' }}">
                                    <td style="text-align:center; color:#64748b; font-weight:600;">{{ $index + 1 }}</td>
                                    <td>
                                        <div class="user-cell">
                                            <div class="user-avatar">{{ $initials }}</div>
                                            <div>
                                                <div class="user-name">{{ $u->name }}</div>
                                                <div class="user-sub">{{ $u->email }}</div>
                                                <div class="user-meta">
                                                    ID #{{ $u->id }} · Ref: {{ $u->referral_code ?? '-' }}
                                                    @if(!empty($u->referral_balance) && $u->referral_balance > 0)
                                                        · <span style="color:#34d399; font-weight:600;">Komisi Rp {{ number_format($u->referral_balance, 0, ',', '.') }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td style="white-space: nowrap;">
                                        <span style="display:inline-block; padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; background:{{ $effPlan === 'free' ? 'rgba(148,163,184,0.18)' : 'rgba(16,185,129,0.2)' }}; color:{{ $effPlan === 'free' ? '#cbd5e1' : '#34d399' }};">
                                            {{ !empty($snap['is_admin']) ? 'ADMIN UNLIMITED' : strtoupper($effPlan) }}
                                        </span>
                                        @if(!empty($snap['is_expired']))
                                            <span style="font-size:10.5px; color:#f87171; font-weight:700; margin-left:4px;">EXPIRED</span>
                                        @endif
                                        @if(in_array($effPlan, ['starter', 'hemat'], true))
                                            <div style="font-size:11.5px; color:#e2e8f0; margin-top:4px; font-weight:600;">
                                                Naskah: Sisa {{ $snap['project_remaining'] ?? 0 }} <span style="color:#94a3b8; font-weight:500;">({{ $snap['project_used'] ?? 0 }}/{{ $snap['project_limit'] ?? 0 }})</span>
                                            </div>
                                        @elseif(!empty($snap['is_unlimited']))
                                            <div style="font-size:11px; color:#a5b4fc; margin-top:4px;">Naskah &amp; Fitur: ∞ Unlimited</div>
                                        @else
                                            <div style="font-size:11px; color:#94a3b8; margin-top:4px;">Draf Free Bab I: {{ ($snap['free_project_used'] ?? 0) > 0 ? 'Terpakai (1/1)' : 'Tersedia (1)' }}</div>
                                        @endif
                                        @if(!empty($snap['expires_label']) && empty($snap['is_admin']))
                                            <div style="font-size:10.5px; color:#64748b; margin-top:2px;">Aktif s/d {{ $snap['expires_label'] }}</div>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="quota-pills-wrap">
                                            @if(!empty($snap['is_unlimited']))
                                                <span class="q-pill inf">Semua 7 Fitur AI: ∞ Unlimited</span>
                                            @else
                                                @foreach($quickKeys as $qk)
                                                    @php
                                                        $qt = $uTools[$qk] ?? null;
                                                        $rem = (int) ($qt['remaining'] ?? 0);
                                                        $lim = (int) ($qt['limit'] ?? 0);
                                                        $cls = $lim === 0 ? '' : ($rem > 0 ? 'ok' : 'zero');
                                                    @endphp
                                                    @if($qt)
                                                        <span class="q-pill {{ $cls }}" title="{{ $qt['label'] }}: Sisa {{ $rem }} dari {{ $lim }}">
                                                            {{ $qt['short'] }} <strong>{{ $rem }}/{{ $lim }}</strong>
                                                        </span>
                                                    @endif
                                                @endforeach
                                            @endif
                                        </div>
                                        <button type="button" class="btn-detail-quota" data-quota="{{ json_encode($modalPayload, JSON_UNESCAPED_UNICODE) }}" onclick="openUserQuotaModal(this)">
                                            Detail 7 Fitur AI →
                                        </button>
                                    </td>
                                    <td style="text-align:center; white-space:nowrap;">
                                        <span class="badge-projects">{{ $u->projects_count ?? 0 }} Proyek</span>
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <div style="color:#f1f5f9; font-weight:500; font-size:12.5px;">{{ $u->created_at ? $u->created_at->copy()->setTimezone('Asia/Jakarta')->format('d M Y, H:i') : '-' }}</div>
                                        <div style="font-size:11px; color:#64748b; margin-top:2px;">{{ $u->created_at ? $u->created_at->diffForHumans() : '' }}</div>
                                    </td>
                                    <td style="text-align:right; white-space:nowrap;">
                                        <div style="display:inline-flex; gap:6px; align-items:center; justify-content:flex-end; flex-wrap:wrap;">
                                            @if((int) ($u->project_quota_used ?? 0) > 0 && in_array($uPlan, ['starter', 'hemat'], true))
                                                <form action="{{ route('admin.users.restoreQuota', ['id' => $u->id]) }}" method="POST" style="display:inline;">
                                                    @csrf
                                                    <button type="submit" title="Pulihkan 1 slot kuota naskah terpakai" style="padding:5px 9px; border-radius:7px; border:1px solid rgba(251,191,36,0.45); background:rgba(245,158,11,0.16); color:#fcd34d; font-size:11px; font-weight:700; cursor:pointer; font-family:inherit;">+1 Kuota</button>
                                                </form>
                                            @endif
                                            <form action="{{ route('admin.users.plan', ['id' => $u->id]) }}" method="POST" style="display:inline-flex; gap:5px; align-items:center;">
                                                @csrf
                                                <select name="plan_code" style="padding:5px 8px; border-radius:7px; border:1px solid rgba(255,255,255,0.16); background:#0f172a; color:#f8fafc; font-size:11.5px; max-width:130px;">
                                                    @foreach(($plans ?? []) as $pCode => $pInfo)
                                                        <option value="{{ $pCode }}" {{ $uPlan === $pCode ? 'selected' : '' }}>{{ $pInfo['name'] }}</option>
                                                    @endforeach
                                                </select>
                                                <label title="Kompensasi Gratis Rp0 (tanpa catat pendapatan)" style="display:inline-flex; align-items:center; gap:3px; font-size:11px; color:#94a3b8; cursor:pointer;">
                                                    <input type="checkbox" name="is_free_grant" value="1" style="accent-color:#6366f1;">
                                                    <span>Rp0</span>
                                                </label>
                                                <button type="submit" style="padding:5px 10px; border-radius:7px; border:none; background:#4f46e5; color:#fff; font-size:11.5px; font-weight:700; cursor:pointer; font-family:inherit;">Simpan</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="empty-state">Tidak ada pengguna ditemukan.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- ======================================================= -->
        <!-- TAB 2: DAFTAR PROYEK SKRIPSI & STATUS UNLOCK            -->
        <!-- ======================================================= -->
        <section id="admin-panel-projects" class="admin-panel">
            <div class="table-card">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th style="width: 44px; text-align:center;">#</th>
                                <th>Judul Proposal / Skripsi</th>
                                <th>Pemilik Akun</th>
                                <th>Prodi</th>
                                <th style="text-align:center;">Akses Bab</th>
                                <th style="text-align:center;">Progres Bab</th>
                                <th>Terakhir Diperbarui</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($projects ?? []) as $pIdx => $proj)
                                <tr>
                                    <td style="text-align:center; color:#64748b; font-weight:600;">{{ $pIdx + 1 }}</td>
                                    <td style="min-width: 240px; max-width: 360px;">
                                        <div style="font-weight:600; color:#f8fafc; line-height:1.45;">{{ $proj->judul }}</div>
                                        <div class="user-meta">Project ID #{{ $proj->id }}</div>
                                    </td>
                                    <td style="min-width: 190px;">
                                        <div class="user-name">{{ $proj->owner_name }}</div>
                                        <div class="user-sub">{{ $proj->owner_email }} (User #{{ $proj->user_id }})</div>
                                    </td>
                                    <td style="font-size:12.5px; max-width:170px;">{{ $proj->prodi ?: '-' }}</td>
                                    <td style="text-align:center;">
                                        @if(!empty($proj->is_full_unlocked))
                                            <span class="badge-unlocked">✓ Full Bab I–V</span>
                                        @else
                                            <span class="badge-locked">Free Bab I</span>
                                        @endif
                                    </td>
                                    <td style="text-align:center;">
                                        <span class="badge-projects">{{ $proj->filled_chapters }} Bab{{ $proj->has_dp ? ' + DP' : '' }}</span>
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <div style="color:#f1f5f9; font-weight:500; font-size:12.5px;">{{ $proj->updated_at ? $proj->updated_at->copy()->setTimezone('Asia/Jakarta')->format('d M Y, H:i') . ' WIB' : '-' }}</div>
                                        <div style="font-size:11px; color:#64748b; margin-top:2px;">{{ $proj->updated_at ? $proj->updated_at->diffForHumans() : '' }}</div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="empty-state">Belum ada proyek skripsi ditemukan.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- ======================================================= -->
        <!-- TAB 3: TRANSAKSI PEMBAYARAN                             -->
        <!-- ======================================================= -->
        <section id="admin-panel-transactions" class="admin-panel">
            <div class="table-card">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Order ID</th>
                                <th>Pengguna</th>
                                <th>Paket</th>
                                <th>Nominal</th>
                                <th>Status</th>
                                <th>Waktu</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($transactions ?? []) as $tx)
                                <tr>
                                    <td style="font-family:monospace; color:#e2e8f0;">{{ $tx->order_id }}</td>
                                    <td>
                                        <div class="user-name">{{ $tx->user_name }}</div>
                                        <div class="user-sub">{{ $tx->user_email }}</div>
                                    </td>
                                    <td>{{ $tx->plan_name }}</td>
                                    <td style="font-weight:700; color:#34d399;">Rp {{ number_format($tx->amount, 0, ',', '.') }}</td>
                                    <td>
                                        <span style="padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; background:{{ $tx->status === 'completed' ? 'rgba(16,185,129,0.2)' : 'rgba(245,158,11,0.2)' }}; color:{{ $tx->status === 'completed' ? '#34d399' : '#fbbf24' }};">
                                            {{ strtoupper($tx->status) }}
                                        </span>
                                    </td>
                                    <td style="white-space:nowrap;">{{ \Carbon\Carbon::parse($tx->created_at)->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="empty-state">Belum ada transaksi tercatat.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- ======================================================= -->
        <!-- TAB 4: PENCAIRAN KOMISI REFERRAL                        -->
        <!-- ======================================================= -->
        <section id="admin-panel-withdrawals" class="admin-panel">
            <div class="table-card">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Pengguna</th>
                                <th>Rekening / e-Wallet</th>
                                <th>Nominal</th>
                                <th>Status</th>
                                <th style="text-align:right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($withdrawals ?? []) as $wd)
                                <tr>
                                    <td>
                                        <div class="user-name">{{ $wd->user_name }}</div>
                                        <div class="user-sub">{{ $wd->user_email }}</div>
                                    </td>
                                    <td>{{ $wd->channel }} · {{ $wd->account_number }} ({{ $wd->account_name }})</td>
                                    <td style="font-weight:700; color:#fcd34d;">Rp {{ number_format($wd->amount, 0, ',', '.') }}</td>
                                    <td>{{ strtoupper($wd->status) }}</td>
                                    <td style="text-align:right; white-space:nowrap;">
                                        @if($wd->status === 'pending')
                                            <div style="display:inline-flex; gap:6px; align-items:center;">
                                                <form action="{{ route('admin.withdrawals.paid', ['id' => $wd->id]) }}" method="POST" style="display:inline;">
                                                    @csrf
                                                    <button type="submit" style="padding:5px 10px; border-radius:7px; border:none; background:#10b981; color:#fff; font-size:11.5px; font-weight:700; cursor:pointer; font-family:inherit;">Tandai Cair</button>
                                                </form>
                                                <form action="{{ route('admin.withdrawals.reject', ['id' => $wd->id]) }}" method="POST" style="display:inline;" onsubmit="return confirm('Tolak pencairan ini dan kembalikan saldo komisi ke pengguna?');">
                                                    @csrf
                                                    <button type="submit" style="padding:5px 10px; border-radius:7px; border:1px solid rgba(248,113,113,0.4); background:rgba(239,68,68,0.16); color:#fca5a5; font-size:11.5px; font-weight:700; cursor:pointer; font-family:inherit;">Tolak &amp; Refund</button>
                                                </form>
                                            </div>
                                        @elseif($wd->status === 'rejected')
                                            <span style="color:#f87171; font-size:12px;">✕ Ditolak (Refund)</span>
                                        @else
                                            <span style="color:#34d399; font-size:12px;">✓ Lunas</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="empty-state">Belum ada permintaan pencairan komisi referral.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <div style="text-align: center; margin-top: 28px; font-size: 12px; color: #475569;">
            SkripsiLab AI Dedicated Owner Console &copy; {{ date('Y') }} &bull; Private &amp; Confidential
        </div>
    </div>

    <!-- Modal Detail Kuota Semua Fitur AI Per Pengguna -->
    <div id="admin-quota-modal" class="admin-modal-bg" role="dialog" aria-modal="true" onclick="if (event.target === this) closeUserQuotaModal()">
        <div class="admin-modal-card">
            <div style="padding: 18px 20px; border-bottom: 1px solid rgba(148,163,184,0.15); display: flex; align-items: center; justify-content: space-between; gap: 10px;">
                <div>
                    <div id="aqm-name" style="font-size: 16px; font-weight: 700; color: #fff;">Detail Kuota Pengguna</div>
                    <div id="aqm-sub" style="font-size: 12px; color: #94a3b8; margin-top: 2px;">-</div>
                </div>
                <button type="button" onclick="closeUserQuotaModal()" style="background:transparent; border:none; color:#94a3b8; font-size:22px; cursor:pointer; line-height:1;">&times;</button>
            </div>
            <div id="aqm-body" style="padding: 18px 20px; max-height: 74vh; overflow-y: auto;"></div>
        </div>
    </div>

    <script>
        function switchAdminTab(tabKey, btnEl) {
            document.querySelectorAll('.admin-tab-btn').forEach(function (b) {
                b.classList.toggle('active', b === btnEl);
            });
            document.querySelectorAll('.admin-panel').forEach(function (p) {
                p.classList.toggle('active', p.id === 'admin-panel-' + tabKey);
            });
        }

        function filterAdminUsers(tier, btnEl) {
            document.querySelectorAll('.filter-chip').forEach(function (c) {
                c.classList.toggle('active', c === btnEl);
            });
            document.querySelectorAll('#admin-users-tbody tr[data-tier]').forEach(function (tr) {
                const rowTier = tr.getAttribute('data-tier');
                tr.style.display = (tier === 'all' || rowTier === tier) ? '' : 'none';
            });
        }

        function escHtml(str) {
            return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        function openUserQuotaModal(btn) {
            let data = null;
            try { data = JSON.parse(btn.getAttribute('data-quota') || '{}'); } catch (e) { return; }
            const modal = document.getElementById('admin-quota-modal');
            const nameEl = document.getElementById('aqm-name');
            const subEl = document.getElementById('aqm-sub');
            const bodyEl = document.getElementById('aqm-body');

            if (nameEl) nameEl.textContent = data.name || 'Pengguna';
            if (subEl) subEl.textContent = `${data.email || '-'} · Tier: ${data.plan || 'FREE'}${data.expires ? ' (s/d ' + data.expires + ')' : ''}`;

            let html = '';
            // Ringkasan Kuota Naskah / Bab
            const projText = data.is_unlimited
                ? '∞ Unlimited Naskah Penuh (Bab I–V)'
                : (data.project_limit > 0
                    ? `Sisa ${data.project_remaining} dari ${data.project_limit} naskah (Terpakai: ${data.project_used})`
                    : `Draf Free Bab I: ${data.free_project_used > 0 ? 'Sudah dipakai (1/1)' : 'Tersedia (1/1)'}`);
            html += `<div style="padding:12px 14px; border-radius:12px; background:rgba(99,102,241,0.12); border:1px solid rgba(99,102,241,0.3); margin-bottom:14px;">
                <div style="font-size:11px; font-weight:700; text-transform:uppercase; color:#a5b4fc; letter-spacing:0.04em;">Kuota Naskah &amp; Bab</div>
                <div style="font-size:14px; font-weight:700; color:#fff; margin-top:4px;">${escHtml(projText)}</div>
            </div>`;

            // Daftar 7 Fitur AI
            html += `<div style="font-size:11.5px; font-weight:700; text-transform:uppercase; color:#94a3b8; letter-spacing:0.05em; margin-bottom:10px;">Sisa Kuota 7 Fitur AI</div>`;
            html += `<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:14px;">`;
            (data.tools || []).forEach(function (t) {
                const isInf = !!t.unlimited;
                const pct = isInf ? 100 : (t.limit > 0 ? Math.min(100, Math.round((t.remaining / t.limit) * 100)) : 0);
                const valStr = isInf ? '∞ Unlimited' : (t.limit === 0 ? 'Terkunci (Paket Berbayar)' : `Sisa ${t.remaining} / ${t.limit} (Terpakai ${t.used})`);
                const valColor = isInf ? '#a5b4fc' : (t.remaining > 0 ? '#6ee7b7' : '#fca5a5');
                html += `<div style="padding:10px 12px; border-radius:11px; background:rgba(30,41,59,0.65); border:1px solid rgba(148,163,184,0.14);">
                    <div style="font-size:12.5px; font-weight:700; color:#f8fafc;">${escHtml(t.label)}</div>
                    <div style="font-size:11.5px; font-weight:600; color:${valColor}; margin-top:3px;">${escHtml(valStr)}</div>
                    <div class="quota-bar-track"><div class="quota-bar-fill" style="width:${pct}%;"></div></div>
                </div>`;
            });
            html += `</div>`;

            // Info Unduhan Free & Bonus Referral
            const dl = data.free_downloads || {};
            const dlDocx = dl.docx_used ? 'Sudah dipakai (1/1)' : 'Tersedia (1/1)';
            const dlPdf = dl.pdf_used ? 'Sudah dipakai (1/1)' : 'Tersedia (1/1)';
            html += `<div style="padding:10px 12px; border-radius:11px; background:rgba(15,23,42,0.7); border:1px solid rgba(148,163,184,0.14); font-size:12px; color:#94a3b8; display:flex; flex-direction:column; gap:4px;">
                <div><strong style="color:#e2e8f0;">Cari Judul &amp; Cari Jurnal DOI:</strong> ∞ Unlimited untuk semua paket</div>
                <div><strong style="color:#e2e8f0;">Coba Gratis Unduh (khusus Free):</strong> Word ${escHtml(dlDocx)} · PDF ${escHtml(dlPdf)}</div>
                <div><strong style="color:#e2e8f0;">Bonus Referral Fitur AI:</strong> +${Number(data.ref_bonus_slots || 0)} slot</div>
            </div>`;

            if (bodyEl) bodyEl.innerHTML = html;
            if (modal) modal.classList.add('open');
        }

        function closeUserQuotaModal() {
            const modal = document.getElementById('admin-quota-modal');
            if (modal) modal.classList.remove('open');
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeUserQuotaModal();
        });
    </script>
</body>
</html>
