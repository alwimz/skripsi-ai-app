<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MetaConversionsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function __construct(
        private BillingService $billing,
        private MetaConversionsService $metaCapi
    ) {
    }
    /**
     * Kode Akses Admin (Passcode).
     * Dapat diatur via .env (ADMIN_PASSWORD), default: 'admin123'
     */
    protected function getAdminPasscode(): string
    {
        $configured = trim((string) config('services.admin_password', ''));

        return $configured !== '' ? $configured : 'admin123';
    }

    /**
     * Periksa apakah akses admin sah (via session PIN terverifikasi atau email admin terverifikasi yang tidak sedang dikunci).
     */
    protected function isAdminAuthorized(Request $request): bool
    {
        if (session('admin_authenticated') === true) {
            return true;
        }

        if (session('admin_locked') === true) {
            return false;
        }

        if (auth()->check()) {
            $adminEmails = ['alwi@gmail.com', 'muhalwisyahrir@gmail.com'];
            if (in_array(strtolower(trim((string) auth()->user()->email)), $adminEmails, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Halaman Dashboard Admin & Statistik Pengguna
     */
    public function index(Request $request)
    {
        if (!$this->isAdminAuthorized($request)) {
            return response()
                ->view('admin.login', [
                    'error' => session('error'),
                    'info' => session('info')
                ])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        $this->billing->ensureSchema();

        // Hitung metrik (gunakan zona waktu WIB / Asia/Jakarta)
        $nowWib = Carbon::now('Asia/Jakarta');
        $todayStartUtc = $nowWib->copy()->startOfDay()->setTimezone('UTC');
        $weekStartUtc = $nowWib->copy()->subDays(7)->setTimezone('UTC');
        $monthStartUtc = $nowWib->copy()->startOfMonth()->setTimezone('UTC');

        $totalUsers = User::count();
        $usersToday = User::where('created_at', '>=', $todayStartUtc)->count();
        $usersThisWeek = User::where('created_at', '>=', $weekStartUtc)->count();
        $usersThisMonth = User::where('created_at', '>=', $monthStartUtc)->count();
        $totalProjects = Project::count();
        $realRevenue = (int) DB::table('transactions')->where('status', 'completed')->sum('amount');
        $totalRevenue = $realRevenue;

        // Pencarian pengguna
        $q = trim($request->query('q', ''));
        $usersQuery = User::withCount('projects')->orderBy('created_at', 'desc');

        if (!empty($q)) {
            $usersQuery->where(function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                      ->orWhere('email', 'like', "%{$q}%");
            });
        }

        $users = $usersQuery->get();

        // Daftar seluruh proyek beserta pemilik akunnya
        $projectsQuery = Project::orderBy('updated_at', 'desc');
        if (!empty($q)) {
            $matchedUserIds = $users->pluck('id')->all();
            $projectsQuery->where(function ($query) use ($q, $matchedUserIds) {
                $query->where('judul', 'like', "%{$q}%")
                    ->orWhere('prodi', 'like', "%{$q}%");
                if (!empty($matchedUserIds)) {
                    $query->orWhereIn('user_id', $matchedUserIds);
                }
            });
        }
        $projectsList = $projectsQuery->take(50)->get();
        $userMap = User::whereIn('id', $projectsList->pluck('user_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        $repairService = app(\App\Services\TargetedStructureRepairService::class);
        $projects = $projectsList->map(function ($p) use ($userMap, $repairService) {
            $owner = $userMap->get($p->user_id);
            if ($owner) {
                $repairService->repairIfTargetProject($p, $owner);
            }
            $filled = 0;
            foreach (['bab1_content', 'bab2_content', 'bab3_content', 'bab4_content', 'bab5_content'] as $col) {
                if (trim((string) $p->{$col}) !== '') {
                    $filled++;
                }
            }
            $hasDp = trim((string) $p->daftar_pustaka) !== '';
            $p->owner_name = $owner->name ?? 'Tidak diketahui';
            $p->owner_email = $owner->email ?? '-';
            $p->filled_chapters = $filled;
            $p->has_dp = $hasDp;
            return $p;
        });

        $txRows = DB::table('transactions')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();
        $wdRows = DB::table('referral_withdrawals')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();

        $extraUserIds = $txRows->pluck('user_id')
            ->merge($wdRows->pluck('user_id'))
            ->filter()
            ->unique()
            ->diff($userMap->keys())
            ->all();
        if (!empty($extraUserIds)) {
            $extraUsers = User::whereIn('id', $extraUserIds)->get(['id', 'name', 'email'])->keyBy('id');
            foreach ($extraUsers as $euId => $euObj) {
                $userMap->put($euId, $euObj);
            }
        }

        $transactions = $txRows->map(function ($tx) use ($userMap) {
            $owner = $userMap->get($tx->user_id);
            $tx->user_name = $owner->name ?? 'User #' . $tx->user_id;
            $tx->user_email = $owner->email ?? '-';
            return $tx;
        });

        $withdrawals = $wdRows->map(function ($w) use ($userMap) {
            $owner = $userMap->get($w->user_id);
            $w->user_name = $owner->name ?? 'User #' . $w->user_id;
            $w->user_email = $owner->email ?? '-';
            return $w;
        });

        $plans = $this->billing->getPlans(true);

        $toolDefs = [
            'paraphrase'       => ['short' => 'Parafrase', 'label' => 'Parafrase Akademik', 'free_base' => 1, 'bonus_eligible' => true],
            'plagiarism'       => ['short' => 'Plagiasi', 'label' => 'Cek Plagiasi', 'free_base' => 1, 'bonus_eligible' => false],
            'ppt'              => ['short' => 'PPT', 'label' => 'Generate PPT Sidang', 'free_base' => 0, 'bonus_eligible' => false],
            'defense'          => ['short' => 'Sidang', 'label' => 'Simulasi Sidang AI', 'free_base' => 0, 'bonus_eligible' => false],
            'stats_analyze'    => ['short' => 'Olah Data', 'label' => 'Olah Data Statistik', 'free_base' => 1, 'bonus_eligible' => true],
            'stats_interpret'  => ['short' => 'Interpretasi', 'label' => 'Interpretasi AI SPSS', 'free_base' => 1, 'bonus_eligible' => true],
            'stats_instrument' => ['short' => 'Instrumen', 'label' => 'Generator Instrumen', 'free_base' => 1, 'bonus_eligible' => true],
        ];

        $paidUsersCount = 0;
        $users->each(function ($u) use ($toolDefs, &$paidUsersCount) {
            $isAdmin = $this->billing->isAdminUser($u);
            $rawPlan = (string) ($u->plan_code ?? 'free');
            $expiresAt = !empty($u->plan_expires_at) ? Carbon::parse($u->plan_expires_at) : null;
            $isExpired = !$isAdmin && $rawPlan !== 'free' && $expiresAt !== null && $expiresAt->isPast();
            $effectivePlan = $isAdmin ? 'unlimited_1y' : ($isExpired ? 'free' : $rawPlan);
            $isUnlimited = $isAdmin || $this->billing->isUnlimitedActive($u);
            $isPaidActive = $isAdmin || $isUnlimited || ($effectivePlan !== 'free');
            if ($isPaidActive && !$isAdmin) {
                $paidUsersCount++;
            }

            $paidTools = $this->billing->getPaidToolStatus($u);
            $freeUsage = $this->billing->getFreeToolUsage($u);
            $refBonusSlots = max(0, (int) ($freeUsage['_ref_bonus_slots'] ?? 0));
            $freeDl = $this->billing->getFreeDownloadStatus($u);

            $toolsList = [];
            foreach ($toolDefs as $tKey => $tMeta) {
                if ($isUnlimited) {
                    $toolsList[$tKey] = [
                        'short' => $tMeta['short'],
                        'label' => $tMeta['label'],
                        'unlimited' => true,
                        'limit' => -1,
                        'used' => 0,
                        'remaining' => -1,
                    ];
                } elseif ($effectivePlan !== 'free') {
                    $st = $paidTools[$tKey] ?? ['limit' => 0, 'used' => 0, 'remaining' => 0];
                    $toolsList[$tKey] = [
                        'short' => $tMeta['short'],
                        'label' => $tMeta['label'],
                        'unlimited' => false,
                        'limit' => (int) ($st['limit'] ?? 0),
                        'used' => (int) ($st['used'] ?? 0),
                        'remaining' => (int) ($st['remaining'] ?? 0),
                    ];
                } else {
                    $baseLim = (int) $tMeta['free_base'];
                    $lim = $baseLim > 0 ? ($baseLim + ($tMeta['bonus_eligible'] ? $refBonusSlots : 0)) : 0;
                    $used = max(0, (int) ($freeUsage[$tKey] ?? 0));
                    $toolsList[$tKey] = [
                        'short' => $tMeta['short'],
                        'label' => $tMeta['label'],
                        'unlimited' => false,
                        'limit' => $lim,
                        'used' => $used,
                        'remaining' => max(0, $lim - $used),
                    ];
                }
            }

            $u->quota_snapshot = [
                'is_admin' => $isAdmin,
                'is_unlimited' => $isUnlimited,
                'is_paid_active' => $isPaidActive,
                'is_expired' => $isExpired,
                'effective_plan' => $effectivePlan,
                'project_limit' => (int) ($u->project_quota_limit ?? 0),
                'project_used' => (int) ($u->project_quota_used ?? 0),
                'project_remaining' => max(0, (int) ($u->project_quota_limit ?? 0) - (int) ($u->project_quota_used ?? 0)),
                'free_project_used' => (int) ($u->free_project_used ?? 0),
                'ref_bonus_slots' => $refBonusSlots,
                'free_downloads' => $freeDl,
                'expires_label' => $expiresAt ? $expiresAt->copy()->timezone('Asia/Jakarta')->format('d M Y') : null,
                'tools' => $toolsList,
            ];
        });

        $pendingWithdrawalsCount = $withdrawals->where('status', 'pending')->count();
        $completedTxCount = $transactions->where('status', 'completed')->count();

        return response()
            ->view('admin.users', compact(
                'totalUsers',
                'usersToday',
                'usersThisWeek',
                'usersThisMonth',
                'totalProjects',
                'totalRevenue',
                'paidUsersCount',
                'pendingWithdrawalsCount',
                'completedTxCount',
                'users',
                'projects',
                'transactions',
                'withdrawals',
                'plans',
                'q'
            ))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function updateUserPlan(Request $request, $id)
    {
        if (!$this->isAdminAuthorized($request)) {
            abort(403);
        }
        $this->billing->ensureSchema();
        $user = User::findOrFail($id);
        $planCode = trim((string) $request->input('plan_code', 'free'));

        if ($planCode === 'free') {
            $user->plan_code = 'free';
            $user->project_quota_limit = 0;
            $user->project_quota_used = 0;
            $user->paid_tool_limits = null;
            $user->paid_tool_used = null;
            $user->plan_expires_at = null;
            $user->save();
            return back()->with('success', "Tier {$user->name} dikembalikan ke Free.");
        }

        $plan = $this->billing->getPlan($planCode);
        if (!$plan) {
            return back()->with('error', 'Kode paket tidak valid.');
        }

        $isFreeGrant = $request->boolean('is_free_grant');
        $txRecord = null;
        $orderId = 'ADM-' . date('ymdHi') . '-' . strtoupper(Str::random(5));
        $amount = $isFreeGrant ? 0 : (int) ($plan['price'] ?? 0);
        if ($amount > 0) {
            $txId = DB::table('transactions')->insertGetId([
                'user_id' => $user->id,
                'order_id' => $orderId,
                'plan_code' => $plan['code'],
                'plan_name' => $plan['name'],
                'amount' => $amount,
                'quota_granted' => (int) ($plan['quota_projects'] ?? 0),
                'duration_days' => (int) ($plan['duration_days'] ?? 30),
                'is_unlimited' => !empty($plan['is_unlimited']),
                'payment_method' => 'whatsapp_admin',
                'payment_number' => '',
                'checkout_url' => '',
                'status' => 'completed',
                'paid_at' => now(),
                'raw_response' => json_encode(['activated_by' => 'admin_panel'], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $txRecord = DB::table('transactions')->where('id', $txId)->first();
        }

        // Aktivasi manual admin tidak mencetak komisi referral otomatis kecuali merupakan transaksi gateway nyata atau diizinkan eksplisit
        $referralTx = ($txRecord && $request->boolean('grant_referral')) ? $txRecord : null;
        $this->billing->activatePackageForUser($user, $planCode, $referralTx);
        if ($amount > 0) {
            $this->metaCapi->sendEvent('Purchase', $user, [
                'content_name' => $plan['name'],
                'content_ids' => [$plan['code']],
                'content_type' => 'product',
                'value' => $amount,
                'currency' => 'IDR',
                'num_items' => 1,
            ], 'pur_' . $orderId, $request, route('billing.plans'));
        }
        $grantNote = $isFreeGrant ? ' (Kompensasi Gratis Rp0)' : '';
        return back()->with('success', "Paket {$plan['name']}{$grantNote} berhasil diaktifkan untuk {$user->name}.");
    }

    /**
     * Pulihkan 1 slot kuota naskah yang terpakai (misalnya saat user menghapus draf kosong).
     */
    public function restoreUserQuota(Request $request, $id)
    {
        if (!$this->isAdminAuthorized($request)) {
            abort(403);
        }
        $this->billing->ensureSchema();
        $user = User::findOrFail($id);

        $affected = DB::table('users')
            ->where('id', $user->id)
            ->whereRaw('COALESCE(project_quota_used, 0) > 0')
            ->decrement('project_quota_used');

        if ($affected < 1) {
            return back()->with('info', "Kuota terpakai {$user->name} sudah 0.");
        }

        return back()->with('success', "1 kuota naskah untuk {$user->name} berhasil dipulihkan.");
    }

    public function markWithdrawalPaid(Request $request, $id)
    {
        if (!$this->isAdminAuthorized($request)) {
            abort(403);
        }
        $this->billing->ensureSchema();
        DB::table('referral_withdrawals')
            ->where('id', $id)
            ->where('status', 'pending')
            ->update([
                'status' => 'paid',
                'updated_at' => now(),
            ]);
        return back()->with('success', 'Status pencairan referral ditandai sudah dibayar.');
    }

    public function rejectWithdrawal(Request $request, $id)
    {
        if (!$this->isAdminAuthorized($request)) {
            abort(403);
        }
        $this->billing->ensureSchema();

        $refunded = DB::transaction(function () use ($id): bool {
            $wd = DB::table('referral_withdrawals')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();
            if (!$wd || $wd->status !== 'pending') {
                return false;
            }
            DB::table('referral_withdrawals')
                ->where('id', $wd->id)
                ->update([
                    'status' => 'rejected',
                    'updated_at' => now(),
                ]);
            if ((int) $wd->amount > 0) {
                User::where('id', $wd->user_id)->increment('referral_balance', (int) $wd->amount);
            }
            return true;
        });

        if (!$refunded) {
            return back()->with('info', 'Permintaan pencairan sudah diproses sebelumnya.');
        }

        return back()->with('success', 'Pencairan ditolak dan saldo komisi telah dikembalikan ke akun pengguna.');
    }

    /**
     * Verifikasi Passcode PIN Admin
     */
    public function login(Request $request)
    {
        $pin = trim((string) $request->input('pin', ''));
        $expected = $this->getAdminPasscode();
        if ($pin !== '' && hash_equals($expected, $pin)) {
            if ($request->hasSession()) {
                $request->session()->regenerate();
            }
            session()->forget('admin_locked');
            session(['admin_authenticated' => true]);
            return redirect()->route('admin.dashboard')->with('success', 'Akses Admin Berhasil Diberikan.');
        }

        return back()->with('error', 'Kode Akses Admin salah. Silakan coba lagi.');
    }

    /**
     * Kunci / Logout Sesi Admin
     */
    public function logout(Request $request)
    {
        session()->forget('admin_authenticated');
        session(['admin_locked' => true]);
        return redirect()->route('admin.dashboard')->with('info', 'Sesi admin telah dikunci.');
    }
}
