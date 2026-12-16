<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Owner Console · SkripsiLab AI</title>
    <link rel="icon" type="image/png" sizes="512x512" href="/images/logo.png?v=3">
    <link rel="shortcut icon" href="/favicon.ico?v=3">
    <link rel="apple-touch-icon" href="/images/logo.png?v=3">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #f8fafc;
            --surface: #ffffff;
            --surface-2: #f1f5f9;
            --border: #e2e8f0;
            --border-strong: #cbd5e1;
            --text: #0f172a;
            --text-sub: #475569;
            --muted: #64748b;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --primary-soft: #eff6ff;
            --green: #059669;
            --green-soft: #ecfdf5;
            --amber: #d97706;
            --amber-soft: #fffbeb;
            --red: #dc2626;
            --red-soft: #fef2f2;
            --radius: 14px;
            --shadow-sm: 0 1px 3px rgba(15, 23, 42, 0.05), 0 1px 2px rgba(15, 23, 42, 0.03);
            --shadow-md: 0 10px 30px -10px rgba(15, 23, 42, 0.12);
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { max-width: 100%; overflow-x: clip; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
        }

        /* Shell Layout */
        .admin-shell {
            display: grid;
            grid-template-columns: 248px minmax(0, 1fr);
            min-height: 100vh;
        }

        /* Sidebar */
        .admin-sidebar {
            background: var(--surface);
            border-right: 1px solid var(--border);
            padding: 20px 14px;
            display: flex;
            flex-direction: column;
            gap: 18px;
            position: sticky;
            top: 0;
            height: 100vh;
            overflow-y: auto;
        }
        .brand-row {
            display: flex; align-items: center; gap: 10px;
            padding: 4px 8px 14px; border-bottom: 1px solid var(--border);
        }
        .brand-logo {
            width: 36px; height: 36px; border-radius: 10px;
            background: var(--primary-soft); border: 1px solid #bfdbfe;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0;
            overflow: hidden;
        }
        .brand-logo img { width: 26px; height: 26px; object-fit: contain; display: block; }
        .brand-name { font-size: 14.5px; font-weight: 800; color: var(--text); letter-spacing: -0.02em; }
        .brand-role {
            display: inline-block; margin-top: 2px; font-size: 10.5px; font-weight: 700;
            color: var(--primary); background: var(--primary-soft); padding: 1px 7px; border-radius: 999px;
        }

        .nav-group-label {
            font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em;
            color: #94a3b8; padding: 0 10px; margin-bottom: 6px;
        }
        .side-nav { display: flex; flex-direction: column; gap: 4px; }
        .admin-tab-btn {
            width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 8px;
            padding: 10px 12px; border-radius: 10px; border: none; background: transparent;
            color: var(--text-sub); font-size: 13.5px; font-weight: 600; cursor: pointer;
            font-family: inherit; transition: all 0.14s ease; text-align: left;
        }
        .admin-tab-btn:hover { background: var(--surface-2); color: var(--text); }
        .admin-tab-btn.active { background: var(--primary-soft); color: var(--primary); }
        .tab-left { display: inline-flex; align-items: center; gap: 9px; min-width: 0; }
        .tab-left svg { width: 16px; height: 16px; flex-shrink: 0; }
        .tab-count {
            font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 999px;
            background: var(--surface-2); color: var(--muted); flex-shrink: 0;
        }
        .admin-tab-btn.active .tab-count { background: #dbeafe; color: #1d4ed8; }
        .tab-count.warn { background: #fef3c7; color: #b45309; }

        .sidebar-footer {
            margin-top: auto; padding-top: 14px; border-top: 1px solid var(--border);
            display: flex; flex-direction: column; gap: 6px;
        }
        .side-link {
            display: flex; align-items: center; gap: 8px; padding: 8px 11px;
            border-radius: 9px; font-size: 12.8px; font-weight: 600; color: var(--text-sub);
            text-decoration: none; border: 1px solid transparent; background: transparent;
            cursor: pointer; font-family: inherit; width: 100%; text-align: left; transition: all 0.14s;
        }
        .side-link:hover { background: var(--surface-2); color: var(--text); }
        .side-link.danger { color: var(--red); }
        .side-link.danger:hover { background: var(--red-soft); border-color: #fecaca; }

        /* Main Area */
        .admin-main {
            padding: 24px 28px 56px;
            max-width: 1240px;
            width: 100%;
            margin: 0 auto;
        }

        .page-top {
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 14px; margin-bottom: 20px;
        }
        .page-title { font-size: 21px; font-weight: 800; letter-spacing: -0.025em; color: var(--text); }
        .page-sub { font-size: 13px; color: var(--muted); margin-top: 2px; }

        .search-form {
            display: flex; align-items: center; gap: 8px;
            background: var(--surface); border: 1px solid var(--border-strong);
            border-radius: 11px; padding: 7px 12px; width: 100%; max-width: 320px;
            box-shadow: var(--shadow-sm);
        }
        .search-form:focus-within { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12); }
        .search-form input {
            border: none; outline: none; background: transparent; width: 100%;
            font-size: 13px; color: var(--text); font-family: inherit;
        }

        /* Flash Alert */
        .flash-banner {
            display: flex; align-items: center; justify-content: space-between; gap: 10px;
            padding: 11px 15px; border-radius: 12px; font-size: 13px; font-weight: 600;
            margin-bottom: 18px;
        }
        .flash-success { background: var(--green-soft); border: 1px solid #a7f3d0; color: #065f46; }
        .flash-info { background: var(--primary-soft); border: 1px solid #bfdbfe; color: #1e40af; }
        .flash-error { background: var(--red-soft); border: 1px solid #fecaca; color: #991b1b; }

        /* KPI Grid */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 22px;
        }
        .kpi-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 15px 16px;
            box-shadow: var(--shadow-sm);
        }
        .kpi-label { font-size: 11.5px; font-weight: 600; color: var(--muted); margin-bottom: 6px; }
        .kpi-val { font-size: 22px; font-weight: 800; letter-spacing: -0.025em; color: var(--text); font-variant-numeric: tabular-nums; }
        .kpi-foot { font-size: 11.5px; color: var(--muted); margin-top: 4px; }
        .kpi-val.green { color: var(--green); }
        .kpi-val.blue { color: var(--primary); }

        /* Panel Visibility */
        .admin-panel { display: none; }
        .admin-panel.active { display: block; }

        /* Toolbar */
        .toolbar-row {
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 10px; margin-bottom: 12px;
        }
        .chip-group { display: flex; flex-wrap: wrap; gap: 6px; }
        .filter-chip {
            padding: 6px 13px; border-radius: 999px;
            border: 1px solid var(--border-strong); background: var(--surface);
            color: var(--text-sub); font-size: 12.5px; font-weight: 600;
            cursor: pointer; font-family: inherit; transition: all 0.14s;
        }
        .filter-chip:hover { border-color: var(--primary); color: var(--primary); }
        .filter-chip.active { background: var(--primary); border-color: var(--primary); color: #fff; }

        /* Clean Card Table */
        .card-box {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 16px;
            box-shadow: var(--shadow-sm);
            overflow: hidden;
        }
        .clean-table { width: 100%; border-collapse: collapse; font-size: 13px; text-align: left; }
        .clean-table thead th {
            background: #f8fafc;
            border-bottom: 1px solid var(--border);
            padding: 11px 16px;
            font-size: 11px; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; color: var(--muted);
        }
        .clean-table tbody tr {
            border-bottom: 1px solid #f1f5f9;
            transition: background 0.12s;
        }
        .clean-table tbody tr:last-child { border-bottom: none; }
        .clean-table tbody tr:hover { background: #f8fafc; }
        .clean-table tbody td {
            padding: 13px 16px;
            vertical-align: middle;
            color: var(--text-sub);
        }

        /* User Info Cell */
        .u-flex { display: flex; align-items: center; gap: 11px; }
        .u-avatar {
            width: 36px; height: 36px; border-radius: 10px;
            background: #e0e7ff; color: #3730a3;
            font-size: 13px; font-weight: 800;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0;
        }
        .u-avatar.paid { background: #dcfce7; color: #166534; }
        .u-name { font-size: 13.5px; font-weight: 700; color: var(--text); line-height: 1.3; }
        .u-email { font-size: 12px; color: var(--muted); word-break: break-all; }
        .u-meta { font-size: 11px; color: #94a3b8; margin-top: 2px; }

        /* Badges */
        .pill {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700;
            white-space: nowrap;
        }
        .pill-paid { background: var(--green-soft); color: #047857; border: 1px solid #a7f3d0; }
        .pill-admin { background: var(--primary-soft); color: #1d4ed8; border: 1px solid #bfdbfe; }
        .pill-free { background: var(--surface-2); color: #475569; border: 1px solid var(--border); }
        .pill-amber { background: var(--amber-soft); color: #b45309; border: 1px solid #fde68a; }
        .pill-red { background: var(--red-soft); color: #b91c1c; border: 1px solid #fecaca; }

        /* Feature Quota Summary */
        .fq-grid { display: flex; flex-wrap: wrap; gap: 5px; max-width: 260px; }
        .fq-tag {
            font-size: 11px; font-weight: 600; padding: 2px 7px; border-radius: 6px;
            background: var(--surface-2); color: var(--text-sub); border: 1px solid var(--border);
            white-space: nowrap;
        }
        .fq-tag.ok { background: #f0fdf4; color: #15803d; border-color: #bbf7d0; }
        .fq-tag.zero { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
        .fq-tag.inf { background: var(--primary-soft); color: #1d4ed8; border-color: #bfdbfe; }

        /* Buttons */
        .btn-sm {
            display: inline-flex; align-items: center; justify-content: center; gap: 5px;
            padding: 7px 12px; border-radius: 9px; font-size: 12px; font-weight: 600;
            cursor: pointer; font-family: inherit; transition: all 0.14s; white-space: nowrap;
            border: 1px solid var(--border-strong); background: var(--surface); color: var(--text);
            text-decoration: none;
        }
        .btn-sm:hover { border-color: var(--primary); color: var(--primary); background: var(--primary-soft); }
        .btn-sm.primary { background: var(--primary); border-color: var(--primary); color: #fff; }
        .btn-sm.primary:hover { background: var(--primary-hover); color: #fff; }
        .btn-sm.success { background: var(--green); border-color: var(--green); color: #fff; }
        .btn-sm.danger { background: var(--red-soft); border-color: #fecaca; color: var(--red); }

        .empty-cell { padding: 44px 16px; text-align: center; color: var(--muted); font-size: 13.5px; }

        /* Modal Drawer */
        .modal-bg {
            position: fixed; inset: 0; background: rgba(15, 23, 42, 0.52); backdrop-filter: blur(4px);
            z-index: 999; display: none; align-items: center; justify-content: center; padding: 16px;
        }
        .modal-bg.open { display: flex; }
        .modal-card {
            width: 100%; max-width: 560px; background: var(--surface);
            border: 1px solid var(--border); border-radius: 18px;
            box-shadow: 0 24px 60px rgba(15, 23, 42, 0.24); overflow: hidden;
            animation: modalPop 0.16s ease-out;
        }
        @keyframes modalPop {
            from { opacity: 0; transform: translateY(8px) scale(0.97); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .modal-head {
            padding: 16px 20px; border-bottom: 1px solid var(--border);
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
        }
        .modal-body { padding: 18px 20px; max-height: 76vh; overflow-y: auto; }
        .modal-tabs {
            display: grid; grid-template-columns: 1fr 1fr; gap: 6px; padding: 4px;
            background: var(--surface-2); border-radius: 11px; margin-bottom: 16px;
        }
        .modal-tab-btn {
            padding: 8px 10px; border-radius: 8px; border: none; background: transparent;
            font-size: 12.5px; font-weight: 700; color: var(--muted); cursor: pointer; font-family: inherit;
        }
        .modal-tab-btn.active { background: var(--surface); color: var(--text); box-shadow: var(--shadow-sm); }

        .q-card-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 14px; }
        .q-card {
            padding: 11px 13px; border-radius: 11px; background: #f8fafc; border: 1px solid var(--border);
        }
        .q-bar { height: 5px; border-radius: 999px; background: #e2e8f0; overflow: hidden; margin-top: 7px; }
        .q-bar-fill { height: 100%; border-radius: 999px; background: var(--primary); }
        .q-bar-fill.zero { background: #ef4444; }
        .q-bar-fill.ok { background: #10b981; }

        .form-field { margin-bottom: 14px; }
        .form-field label { display: block; font-size: 12.5px; font-weight: 700; color: var(--text); margin-bottom: 6px; }
        .form-select-clean {
            width: 100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border-strong);
            background: var(--surface); color: var(--text); font-size: 13.5px; font-family: inherit;
        }

        /* Mobile & Tablet Responsive: Zero horizontal overflow, clean stacked cards */
        @media (max-width: 1080px) {
            .kpi-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 920px) {
            .admin-shell { grid-template-columns: 1fr; }
            .admin-sidebar {
                position: sticky; top: 0; height: auto; z-index: 40;
                border-right: none; border-bottom: 1px solid var(--border);
                padding: 12px 14px; gap: 10px;
            }
            .brand-row { padding: 0 0 10px; }
            .nav-group-label { display: none; }
            .side-nav { flex-direction: row; overflow-x: auto; padding-bottom: 2px; }
            .admin-tab-btn { width: auto; white-space: nowrap; padding: 8px 12px; font-size: 12.5px; }
            .sidebar-footer {
                margin-top: 0; padding-top: 8px; flex-direction: row; flex-wrap: wrap; gap: 6px;
            }
            .side-link { width: auto; padding: 6px 10px; font-size: 12px; border-color: var(--border); }
            .admin-main { padding: 16px 14px 44px; }
        }
        @media (max-width: 780px) {
            .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .search-form { max-width: 100%; }
            .clean-table thead { display: none; }
            .clean-table, .clean-table tbody, .clean-table tr, .clean-table td { display: block; width: 100%; }
            .clean-table tbody tr {
                padding: 14px; border-bottom: 8px solid #f1f5f9;
            }
            .clean-table tbody td {
                padding: 6px 0; border: none; display: flex; justify-content: space-between;
                align-items: flex-start; gap: 12px; text-align: right;
            }
            .clean-table tbody td::before {
                content: attr(data-label);
                font-size: 11px; font-weight: 700; text-transform: uppercase;
                letter-spacing: 0.04em; color: var(--muted); flex-shrink: 0; text-align: left;
                padding-top: 2px;
            }
            .clean-table tbody td.td-primary { display: block; text-align: left; padding-bottom: 10px; border-bottom: 1px solid #f1f5f9; margin-bottom: 6px; }
            .clean-table tbody td.td-primary::before { display: none; }
            .fq-grid { justify-content: flex-end; max-width: 100%; }
            .q-card-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <div class="admin-shell">
        <!-- Sidebar Navigation -->
        <aside class="admin-sidebar">
            <div class="brand-row">
                <div class="brand-logo">
                    <img src="/images/logo.png?v=3" alt="SkripsiLab AI">
                </div>
                <div>
                    <div class="brand-name">SkripsiLab AI</div>
                    <span class="brand-role">Owner Console</span>
                </div>
            </div>

            <div>
                <div class="nav-group-label">Menu Utama</div>
                <nav class="side-nav" role="tablist" aria-label="Menu Admin">
                    <button type="button" class="admin-tab-btn active" id="admin-tab-users" onclick="switchAdminTab('users', this)">
                        <span class="tab-left">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                            <span>Pengguna &amp; Kuota</span>
                        </span>
                        <span class="tab-count">{{ count($users) }}</span>
                    </button>

                    <button type="button" class="admin-tab-btn" id="admin-tab-projects" onclick="switchAdminTab('projects', this)">
                        <span class="tab-left">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                            <span>Proyek Skripsi</span>
                        </span>
                        <span class="tab-count">{{ isset($projects) ? count($projects) : 0 }}</span>
                    </button>

                    <button type="button" class="admin-tab-btn" id="admin-tab-transactions" onclick="switchAdminTab('transactions', this)">
                        <span class="tab-left">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                            <span>Transaksi</span>
                        </span>
                        <span class="tab-count">{{ isset($transactions) ? count($transactions) : 0 }}</span>
                    </button>

                    <button type="button" class="admin-tab-btn" id="admin-tab-withdrawals" onclick="switchAdminTab('withdrawals', this)">
                        <span class="tab-left">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                            <span>Pencairan</span>
                        </span>
                        <span class="tab-count {{ ($pendingWithdrawalsCount ?? 0) > 0 ? 'warn' : '' }}">{{ isset($withdrawals) ? count($withdrawals) : 0 }}</span>
                    </button>
                </nav>
            </div>

            <div class="sidebar-footer">
                <a href="{{ route('admin.dashboard') }}" class="side-link">↻ Muat Ulang Data</a>
                <a href="{{ route('home') }}" target="_blank" class="side-link">↗ Buka Web Utama</a>
                <form action="{{ route('admin.logout') }}" method="POST" style="margin:0;">
                    @csrf
                    <button type="submit" class="side-link danger">🔒 Kunci Sesi Admin</button>
                </form>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="admin-main">
            <div class="page-top">
                <div>
                    <h1 class="page-title" id="admin-page-heading">Pengguna &amp; Kuota Fitur AI</h1>
                    <p class="page-sub">Pantau paket aktif, kuota naskah, dan sisa 6 fitur AI per akun secara real-time.</p>
                </div>
                <form action="{{ route('admin.dashboard') }}" method="GET" class="search-form">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="text" name="q" value="{{ $q ?? '' }}" placeholder="Cari nama, email, atau judul..." autocomplete="off">
                    @if(!empty($q))
                        <a href="{{ route('admin.dashboard') }}" style="color:#64748b; text-decoration:none; font-size:16px; line-height:1;" title="Reset">&times;</a>
                    @endif
                </form>
            </div>

            @if(session('success'))
                <div class="flash-banner flash-success"><span>✓ {{ session('success') }}</span></div>
            @endif
            @if(session('info'))
                <div class="flash-banner flash-info"><span>ℹ {{ session('info') }}</span></div>
            @endif
            @if(session('error'))
                <div class="flash-banner flash-error"><span>⚠ {{ session('error') }}</span></div>
            @endif

            <!-- 5 KPI Cards -->
            <div class="kpi-grid">
                <div class="kpi-card">
                    <div class="kpi-label">Total Pengguna</div>
                    <div class="kpi-val">{{ number_format($totalUsers, 0, ',', '.') }}</div>
                    <div class="kpi-foot">Bulan ini +{{ number_format($usersThisMonth, 0, ',', '.') }}</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Daftar Hari Ini</div>
                    <div class="kpi-val green">+{{ number_format($usersToday, 0, ',', '.') }}</div>
                    <div class="kpi-foot">7 hari: {{ number_format($usersThisWeek, 0, ',', '.') }} akun</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Paket Berbayar</div>
                    <div class="kpi-val blue">{{ number_format($paidUsersCount ?? 0, 0, ',', '.') }}</div>
                    <div class="kpi-foot">Starter / Hemat / Pro</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Total Proyek</div>
                    <div class="kpi-val">{{ number_format($totalProjects, 0, ',', '.') }}</div>
                    <div class="kpi-foot">Proposal &amp; Skripsi</div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-label">Pendapatan</div>
                    <div class="kpi-val green" style="font-size:19px;">Rp {{ number_format($totalRevenue ?? 0, 0, ',', '.') }}</div>
                    <div class="kpi-foot">{{ $completedTxCount ?? 0 }} transaksi selesai</div>
                </div>
            </div>

            <!-- =================================================== -->
            <!-- TAB 1: PENGGUNA & KUOTA                             -->
            <!-- =================================================== -->
            <section id="admin-panel-users" class="admin-panel active">
                <div class="toolbar-row">
                    <div class="chip-group">
                        <button type="button" class="filter-chip active" onclick="filterAdminUsers('all', this)">Semua ({{ count($users) }})</button>
                        <button type="button" class="filter-chip" onclick="filterAdminUsers('paid', this)">Berbayar / Aktif</button>
                        <button type="button" class="filter-chip" onclick="filterAdminUsers('free', this)">Free</button>
                    </div>
                    <span style="font-size:12px; color:var(--muted);">Klik <strong>Kelola / Kuota</strong> untuk lihat 6 fitur AI atau ubah paket.</span>
                </div>

                <div class="card-box">
                    <table class="clean-table">
                        <thead>
                            <tr>
                                <th>Pengguna</th>
                                <th>Paket &amp; Naskah</th>
                                <th>Sisa Kuota Fitur AI</th>
                                <th>Proyek &amp; Daftar</th>
                                <th style="text-align:right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="admin-users-tbody">
                            @forelse($users as $u)
                                @php
                                    $initials = strtoupper(substr(trim($u->name ?: 'M'), 0, 1));
                                    $snap = $u->quota_snapshot ?? [];
                                    $uPlan = $u->plan_code ?? 'free';
                                    $effPlan = $snap['effective_plan'] ?? $uPlan;
                                    $isPaidRow = !empty($snap['is_paid_active']);
                                    $uTools = $snap['tools'] ?? [];
                                    $quickKeys = ['paraphrase', 'ppt', 'defense', 'stats_analyze', 'stats_interpret'];
                                    $modalPayload = [
                                        'id' => $u->id,
                                        'name' => $u->name,
                                        'email' => $u->email,
                                        'plan_code' => $uPlan,
                                        'plan_label' => !empty($snap['is_admin']) ? 'ADMIN UNLIMITED' : (strtoupper($effPlan) . (!empty($snap['is_expired']) ? ' (EXPIRED)' : '')),
                                        'expires' => $snap['expires_label'] ?? null,
                                        'is_unlimited' => !empty($snap['is_unlimited']),
                                        'can_restore_quota' => ((int) ($u->project_quota_used ?? 0) > 0 && in_array($uPlan, ['starter', 'hemat'], true)),
                                        'project_remaining' => $snap['project_remaining'] ?? 0,
                                        'project_used' => $snap['project_used'] ?? 0,
                                        'project_limit' => $snap['project_limit'] ?? 0,
                                        'free_project_used' => $snap['free_project_used'] ?? 0,
                                        'ref_bonus_slots' => $snap['ref_bonus_slots'] ?? 0,
                                        'free_downloads' => $snap['free_downloads'] ?? [],
                                        'tools' => array_values($uTools),
                                        'plan_url' => route('admin.users.plan', ['id' => $u->id]),
                                        'restore_url' => route('admin.users.restoreQuota', ['id' => $u->id]),
                                    ];
                                @endphp
                                <tr data-tier="{{ $isPaidRow ? 'paid' : 'free' }}">
                                    <td class="td-primary">
                                        <div class="u-flex">
                                            <div class="u-avatar {{ $isPaidRow ? 'paid' : '' }}">{{ $initials }}</div>
                                            <div>
                                                <div class="u-name">{{ $u->name }}</div>
                                                <div class="u-email">{{ $u->email }}</div>
                                                <div class="u-meta">
                                                    #{{ $u->id }} · Ref {{ $u->referral_code ?? '-' }}
                                                    @if(!empty($u->referral_balance) && $u->referral_balance > 0)
                                                        · <strong style="color:var(--green);">Komisi Rp {{ number_format($u->referral_balance, 0, ',', '.') }}</strong>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td data-label="Paket & Naskah">
                                        <div>
                                            @if(!empty($snap['is_admin']))
                                                <span class="pill pill-admin">ADMIN</span>
                                            @elseif($effPlan !== 'free')
                                                <span class="pill pill-paid">{{ strtoupper($effPlan) }}</span>
                                            @else
                                                <span class="pill pill-free">FREE</span>
                                            @endif
                                            @if(!empty($snap['is_expired']))
                                                <span class="pill pill-red" style="margin-left:4px;">EXPIRED</span>
                                            @endif
                                            <div style="font-size:12px; color:var(--text); font-weight:600; margin-top:4px;">
                                                @if(!empty($snap['is_unlimited']))
                                                    Naskah: ∞ Unlimited
                                                @elseif(in_array($effPlan, ['starter', 'hemat'], true))
                                                    Naskah: Sisa {{ $snap['project_remaining'] ?? 0 }} ({{ $snap['project_used'] ?? 0 }}/{{ $snap['project_limit'] ?? 0 }})
                                                @else
                                                    Draf Free: {{ ($snap['free_project_used'] ?? 0) > 0 ? 'Terpakai (1/1)' : 'Tersedia (1)' }}
                                                @endif
                                            </div>
                                            @if(!empty($snap['expires_label']) && empty($snap['is_admin']))
                                                <div style="font-size:11px; color:var(--muted);">s/d {{ $snap['expires_label'] }}</div>
                                            @endif
                                        </div>
                                    </td>
                                    <td data-label="Kuota Fitur AI">
                                        <div class="fq-grid">
                                            @if(!empty($snap['is_unlimited']))
                                                <span class="fq-tag inf">Semua 6 Fitur: ∞</span>
                                            @else
                                                @foreach($quickKeys as $qk)
                                                    @php
                                                        $qt = $uTools[$qk] ?? null;
                                                        $rem = (int) ($qt['remaining'] ?? 0);
                                                        $lim = (int) ($qt['limit'] ?? 0);
                                                        $cls = $lim === 0 ? '' : ($rem > 0 ? 'ok' : 'zero');
                                                    @endphp
                                                    @if($qt)
                                                        <span class="fq-tag {{ $cls }}">{{ $qt['short'] }} {{ $rem }}/{{ $lim }}</span>
                                                    @endif
                                                @endforeach
                                            @endif
                                        </div>
                                    </td>
                                    <td data-label="Proyek & Daftar">
                                        <div>
                                            <span class="pill pill-amber">{{ $u->projects_count ?? 0 }} Proyek</span>
                                            <div style="font-size:11.5px; color:var(--muted); margin-top:4px;">
                                                {{ $u->created_at ? $u->created_at->copy()->setTimezone('Asia/Jakarta')->format('d M Y, H:i') : '-' }}
                                            </div>
                                        </div>
                                    </td>
                                    <td data-label="Aksi" style="text-align:right; white-space:nowrap;">
                                        <div style="display:inline-flex; gap:6px; justify-content:flex-end;">
                                            <button type="button" class="btn-sm" data-quota="{{ json_encode($modalPayload, JSON_UNESCAPED_UNICODE) }}" onclick="openUserModal(this, 'quota')">
                                                Detail 6 Fitur AI
                                            </button>
                                            <button type="button" class="btn-sm primary" data-quota="{{ json_encode($modalPayload, JSON_UNESCAPED_UNICODE) }}" onclick="openUserModal(this, 'manage')">
                                                Kelola
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="empty-cell">Tidak ada pengguna ditemukan.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- =================================================== -->
            <!-- TAB 2: PROYEK SKRIPSI                               -->
            <!-- =================================================== -->
            <section id="admin-panel-projects" class="admin-panel">
                <div class="card-box">
                    <table class="clean-table">
                        <thead>
                            <tr>
                                <th>Judul Proposal / Skripsi</th>
                                <th>Pemilik Akun</th>
                                <th>Prodi</th>
                                <th>Status &amp; Progres</th>
                                <th>Diperbarui</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($projects ?? []) as $proj)
                                <tr>
                                    <td class="td-primary" style="max-width: 360px;">
                                        <div style="font-weight:700; color:var(--text); line-height:1.4;">{{ $proj->judul }}</div>
                                        <div class="u-meta">Project #{{ $proj->id }}</div>
                                    </td>
                                    <td data-label="Pemilik">
                                        <div>
                                            <div class="u-name">{{ $proj->owner_name }}</div>
                                            <div class="u-email">{{ $proj->owner_email }}</div>
                                        </div>
                                    </td>
                                    <td data-label="Prodi" style="max-width:170px;">{{ $proj->prodi ?: '-' }}</td>
                                    <td data-label="Status">
                                        <div style="display:flex; flex-direction:column; gap:4px; align-items:flex-start;">
                                            @if(!empty($proj->is_full_unlocked))
                                                <span class="pill pill-paid">✓ Full Bab I–V</span>
                                            @else
                                                <span class="pill pill-free">Free Bab I</span>
                                            @endif
                                            <span class="pill pill-amber">{{ $proj->filled_chapters }} Bab{{ $proj->has_dp ? ' + DP' : '' }}</span>
                                        </div>
                                    </td>
                                    <td data-label="Diperbarui" style="white-space:nowrap;">
                                        <div style="font-weight:600; color:var(--text); font-size:12.5px;">{{ $proj->updated_at ? $proj->updated_at->copy()->setTimezone('Asia/Jakarta')->format('d M Y, H:i') : '-' }}</div>
                                        <div style="font-size:11px; color:var(--muted);">{{ $proj->updated_at ? $proj->updated_at->diffForHumans() : '' }}</div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="empty-cell">Belum ada proyek skripsi ditemukan.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- =================================================== -->
            <!-- TAB 3: TRANSAKSI                                    -->
            <!-- =================================================== -->
            <section id="admin-panel-transactions" class="admin-panel">
                <div class="card-box">
                    <table class="clean-table">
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
                                    <td class="td-primary" style="font-family:monospace; font-weight:700; color:var(--text);">{{ $tx->order_id }}</td>
                                    <td data-label="Pengguna">
                                        <div>
                                            <div class="u-name">{{ $tx->user_name }}</div>
                                            <div class="u-email">{{ $tx->user_email }}</div>
                                        </div>
                                    </td>
                                    <td data-label="Paket">{{ $tx->plan_name }}</td>
                                    <td data-label="Nominal" style="font-weight:700; color:var(--green); font-variant-numeric:tabular-nums;">Rp {{ number_format($tx->amount, 0, ',', '.') }}</td>
                                    <td data-label="Status">
                                        <span class="pill {{ $tx->status === 'completed' ? 'pill-paid' : 'pill-amber' }}">{{ strtoupper($tx->status) }}</span>
                                    </td>
                                    <td data-label="Waktu" style="white-space:nowrap;">{{ \Carbon\Carbon::parse($tx->created_at)->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="empty-cell">Belum ada transaksi tercatat.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- =================================================== -->
            <!-- TAB 4: PENCAIRAN KOMISI REFERRAL                    -->
            <!-- =================================================== -->
            <section id="admin-panel-withdrawals" class="admin-panel">
                <div class="card-box">
                    <table class="clean-table">
                        <thead>
                            <tr>
                                <th>Pengguna</th>
                                <th>Tujuan Pencairan</th>
                                <th>Nominal</th>
                                <th>Status</th>
                                <th style="text-align:right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($withdrawals ?? []) as $wd)
                                <tr>
                                    <td class="td-primary">
                                        <div class="u-name">{{ $wd->user_name }}</div>
                                        <div class="u-email">{{ $wd->user_email }}</div>
                                    </td>
                                    <td data-label="Tujuan">{{ $wd->channel }} · {{ $wd->account_number }} ({{ $wd->account_name }})</td>
                                    <td data-label="Nominal" style="font-weight:700; color:var(--text); font-variant-numeric:tabular-nums;">Rp {{ number_format($wd->amount, 0, ',', '.') }}</td>
                                    <td data-label="Status">
                                        <span class="pill {{ $wd->status === 'paid' ? 'pill-paid' : ($wd->status === 'rejected' ? 'pill-red' : 'pill-amber') }}">{{ strtoupper($wd->status) }}</span>
                                    </td>
                                    <td data-label="Aksi" style="text-align:right; white-space:nowrap;">
                                        @if($wd->status === 'pending')
                                            <div style="display:inline-flex; gap:6px;">
                                                <form action="{{ route('admin.withdrawals.paid', ['id' => $wd->id]) }}" method="POST" style="display:inline;">
                                                    @csrf
                                                    <button type="submit" class="btn-sm success">Tandai Cair</button>
                                                </form>
                                                <form action="{{ route('admin.withdrawals.reject', ['id' => $wd->id]) }}" method="POST" style="display:inline;" onsubmit="return confirm('Tolak pencairan ini dan kembalikan saldo komisi ke pengguna?');">
                                                    @csrf
                                                    <button type="submit" class="btn-sm danger">Tolak</button>
                                                </form>
                                            </div>
                                        @elseif($wd->status === 'rejected')
                                            <span style="color:var(--red); font-size:12px; font-weight:600;">Ditolak (Refund)</span>
                                        @else
                                            <span style="color:var(--green); font-size:12px; font-weight:600;">✓ Lunas</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="empty-cell">Belum ada permintaan pencairan komisi referral.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>

    <!-- Modal Unified: Detail 6 Fitur AI + Kelola Paket & Kuota User -->
    <div id="admin-quota-modal" class="modal-bg" role="dialog" aria-modal="true" onclick="if (event.target === this) closeUserModal()">
        <div class="modal-card">
            <div class="modal-head">
                <div>
                    <div id="aqm-name" style="font-size:16px; font-weight:800; color:var(--text);">Detail Pengguna</div>
                    <div id="aqm-sub" style="font-size:12px; color:var(--muted); margin-top:2px;">-</div>
                </div>
                <button type="button" onclick="closeUserModal()" style="background:transparent; border:none; color:var(--muted); font-size:22px; cursor:pointer; line-height:1;">&times;</button>
            </div>
            <div class="modal-body">
                <div class="modal-tabs">
                    <button type="button" id="aqm-tab-quota" class="modal-tab-btn active" onclick="switchModalTab('quota')">Sisa Kuota 6 Fitur AI</button>
                    <button type="button" id="aqm-tab-manage" class="modal-tab-btn" onclick="switchModalTab('manage')">Kelola Paket &amp; Kuota</button>
                </div>

                <!-- Sub-pane 1: Sisa Kuota Lengkap -->
                <div id="aqm-pane-quota"></div>

                <!-- Sub-pane 2: Kelola Paket & Pulihkan Kuota -->
                <div id="aqm-pane-manage" style="display:none;">
                    <form id="aqm-plan-form" method="POST" action="">
                        @csrf
                        <div class="form-field">
                            <label for="aqm-plan-select">Pilih Paket / Tier Pengguna</label>
                            <select id="aqm-plan-select" name="plan_code" class="form-select-clean">
                                @foreach(($plans ?? []) as $pCode => $pInfo)
                                    <option value="{{ $pCode }}">{{ $pInfo['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-field" style="padding:11px 13px; border-radius:10px; background:#f8fafc; border:1px solid var(--border);">
                            <label style="display:flex; align-items:flex-start; gap:9px; margin:0; font-weight:500; cursor:pointer;">
                                <input type="checkbox" name="is_free_grant" value="1" style="margin-top:3px; accent-color:var(--primary);">
                                <span style="font-size:12.5px; color:var(--text-sub); line-height:1.45;">
                                    <strong style="color:var(--text);">Kompensasi Gratis (Rp0)</strong><br>
                                    Centang jika aktivasi bonus/kompensasi agar tidak menambah catatan pendapatan &amp; komisi referral.
                                </span>
                            </label>
                        </div>
                        <button type="submit" class="btn-sm primary" style="width:100%; padding:11px; font-size:13.5px;">
                            Simpan Perubahan Paket
                        </button>
                    </form>

                    <div id="aqm-restore-wrap" style="display:none; margin-top:16px; padding-top:16px; border-top:1px solid var(--border);">
                        <div style="font-size:12.5px; font-weight:700; color:var(--text); margin-bottom:4px;">Pulihkan Slot Kuota Naskah</div>
                        <p style="font-size:12px; color:var(--muted); margin-bottom:10px;">Kembalikan +1 slot kuota naskah terpakai untuk akun ini (misal saat draf gagal atau kompensasi).</p>
                        <form id="aqm-restore-form" method="POST" action="">
                            @csrf
                            <button type="submit" class="btn-sm" style="width:100%; padding:10px; background:var(--amber-soft); border-color:#fcd34d; color:#b45309; font-size:13px;">
                                +1 Pulihkan Kuota Naskah
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const ADMIN_HEADINGS = {
            users: 'Pengguna & Kuota Fitur AI',
            projects: 'Daftar Proyek Skripsi',
            transactions: 'Riwayat Transaksi',
            withdrawals: 'Permintaan Pencairan Referral'
        };

        function switchAdminTab(tabKey, btnEl) {
            document.querySelectorAll('.admin-tab-btn').forEach(function (b) {
                b.classList.toggle('active', b === btnEl);
            });
            document.querySelectorAll('.admin-panel').forEach(function (p) {
                p.classList.toggle('active', p.id === 'admin-panel-' + tabKey);
            });
            const h = document.getElementById('admin-page-heading');
            if (h && ADMIN_HEADINGS[tabKey]) h.textContent = ADMIN_HEADINGS[tabKey];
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

        function switchModalTab(mode) {
            const isQuota = (mode === 'quota');
            const tQ = document.getElementById('aqm-tab-quota');
            const tM = document.getElementById('aqm-tab-manage');
            const pQ = document.getElementById('aqm-pane-quota');
            const pM = document.getElementById('aqm-pane-manage');
            if (tQ) tQ.classList.toggle('active', isQuota);
            if (tM) tM.classList.toggle('active', !isQuota);
            if (pQ) pQ.style.display = isQuota ? 'block' : 'none';
            if (pM) pM.style.display = !isQuota ? 'block' : 'none';
        }

        function openUserModal(btn, initialTab) {
            let data = null;
            try { data = JSON.parse(btn.getAttribute('data-quota') || '{}'); } catch (e) { return; }

            const modal = document.getElementById('admin-quota-modal');
            const nameEl = document.getElementById('aqm-name');
            const subEl = document.getElementById('aqm-sub');
            const quotaPane = document.getElementById('aqm-pane-quota');
            const planForm = document.getElementById('aqm-plan-form');
            const planSelect = document.getElementById('aqm-plan-select');
            const restoreWrap = document.getElementById('aqm-restore-wrap');
            const restoreForm = document.getElementById('aqm-restore-form');

            if (nameEl) nameEl.textContent = data.name || 'Pengguna';
            if (subEl) subEl.textContent = `${data.email || '-'} · ${data.plan_label || 'FREE'}${data.expires ? ' (s/d ' + data.expires + ')' : ''}`;

            const projText = data.is_unlimited
                ? '∞ Unlimited Naskah Penuh (Bab I–V)'
                : (data.project_limit > 0
                    ? `Sisa ${data.project_remaining} dari ${data.project_limit} naskah (Terpakai: ${data.project_used})`
                    : `Draf Free Bab I: ${data.free_project_used > 0 ? 'Sudah dipakai (1/1)' : 'Tersedia (1/1)'}`);

            let html = `<div style="padding:12px 14px; border-radius:12px; background:var(--primary-soft); border:1px solid #bfdbfe; margin-bottom:14px;">
                <div style="font-size:11px; font-weight:700; text-transform:uppercase; color:var(--primary); letter-spacing:0.04em;">Kuota Naskah &amp; Bab</div>
                <div style="font-size:14px; font-weight:800; color:var(--text); margin-top:3px;">${escHtml(projText)}</div>
            </div>`;

            html += `<div class="q-card-grid">`;
            (data.tools || []).forEach(function (t) {
                const isInf = !!t.unlimited;
                const pct = isInf ? 100 : (t.limit > 0 ? Math.min(100, Math.round((t.remaining / t.limit) * 100)) : 0);
                const valStr = isInf ? '∞ Unlimited' : (t.limit === 0 ? 'Terkunci (Paket Berbayar)' : `Sisa ${t.remaining}/${t.limit} (Pakai ${t.used})`);
                const fillCls = isInf ? '' : (t.remaining > 0 ? 'ok' : 'zero');
                const txtColor = isInf ? '#1d4ed8' : (t.remaining > 0 ? '#047857' : '#b91c1c');
                html += `<div class="q-card">
                    <div style="font-size:12.5px; font-weight:700; color:var(--text);">${escHtml(t.label)}</div>
                    <div style="font-size:11.5px; font-weight:600; color:${txtColor}; margin-top:2px;">${escHtml(valStr)}</div>
                    <div class="q-bar"><div class="q-bar-fill ${fillCls}" style="width:${pct}%;"></div></div>
                </div>`;
            });
            html += `</div>`;

            const dl = data.free_downloads || {};
            const dlDocx = dl.docx_used ? 'Terpakai (1/1)' : 'Tersedia (1/1)';
            const dlPdf = dl.pdf_used ? 'Terpakai (1/1)' : 'Tersedia (1/1)';
            html += `<div style="padding:11px 13px; border-radius:11px; background:#f8fafc; border:1px solid var(--border); font-size:12px; color:var(--text-sub); display:flex; flex-direction:column; gap:4px;">
                <div><strong>Cari Judul &amp; Cari Jurnal DOI:</strong> ∞ Unlimited</div>
                <div><strong>Unduh Gratis (Free):</strong> Word ${escHtml(dlDocx)} · PDF ${escHtml(dlPdf)}</div>
                <div><strong>Bonus Referral Fitur AI:</strong> +${Number(data.ref_bonus_slots || 0)} slot</div>
            </div>`;

            if (quotaPane) quotaPane.innerHTML = html;
            if (planForm) planForm.action = data.plan_url || '';
            if (planSelect && data.plan_code) planSelect.value = data.plan_code;
            if (restoreWrap) restoreWrap.style.display = data.can_restore_quota ? 'block' : 'none';
            if (restoreForm) restoreForm.action = data.restore_url || '';

            switchModalTab(initialTab || 'quota');
            if (modal) modal.classList.add('open');
        }

        function closeUserModal() {
            const modal = document.getElementById('admin-quota-modal');
            if (modal) modal.classList.remove('open');
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeUserModal();
        });
    </script>
</body>
</html>
