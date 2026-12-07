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
     * Periksa apakah akses admin sah (via session, query key ?key=..., atau email admin terdaftar).
     */
    protected function isAdminAuthorized(Request $request): bool
    {
        // 1. Cek jika menyertakan parameter URL langsung (misal: /admin?key=admin123 atau /admin?pin=admin123)
        $queryKey = $request->query('key') ?? $request->query('pin');
        if (!empty($queryKey) && $queryKey === $this->getAdminPasscode()) {
            session(['admin_authenticated' => true]);
            return true;
        }

        // 2. Cek session admin
        if (session('admin_authenticated') === true) {
            return true;
        }

        // 3. Cek jika sedang login sebagai email admin
        if (auth()->check()) {
            $adminEmails = ['alwi@gmail.com', 'muhalwisyahrir@gmail.com'];
            if (in_array(strtolower(trim(auth()->user()->email)), $adminEmails)) {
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

        $transactions = DB::table('transactions')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(function ($tx) use ($userMap) {
                $owner = $userMap->get($tx->user_id) ?? User::find($tx->user_id);
                $tx->user_name = $owner->name ?? 'User #' . $tx->user_id;
                $tx->user_email = $owner->email ?? '-';
                return $tx;
            });

        $withdrawals = DB::table('referral_withdrawals')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(function ($w) {
                $owner = User::find($w->user_id);
                $w->user_name = $owner->name ?? 'User #' . $w->user_id;
                $w->user_email = $owner->email ?? '-';
                return $w;
            });

        $plans = $this->billing->getPlans(true);

        return response()
            ->view('admin.users', compact(
                'totalUsers',
                'usersToday',
                'usersThisWeek',
                'usersThisMonth',
                'totalProjects',
                'totalRevenue',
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

        $txRecord = null;
        $orderId = 'ADM-' . date('ymdHi') . '-' . strtoupper(Str::random(5));
        $amount = (int) ($plan['price'] ?? 0);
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

        $this->billing->activatePackageForUser($user, $planCode, $txRecord);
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
        return back()->with('success', "Paket {$plan['name']} berhasil diaktifkan untuk {$user->name}.");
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

    /**
     * Verifikasi Passcode PIN Admin
     */
    public function login(Request $request)
    {
        $pin = trim($request->input('pin', ''));
        if ($pin === $this->getAdminPasscode()) {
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
        return redirect()->route('admin.dashboard')->with('info', 'Sesi admin telah dikunci.');
    }
}
