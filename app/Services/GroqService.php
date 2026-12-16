<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class GroqService
{
    private function sslVerifyOption(): bool|string
    {
        $caBundle = base_path('cacert.pem');
        return is_file($caBundle) ? $caBundle : true;
    }

    public static function getGlobalAdminUserIds(): array
    {
        try {
            if (!Schema::hasTable('users')) {
                return [];
            }
            return DB::table('users')
                ->whereIn(DB::raw('LOWER(email)'), ['alwi@gmail.com', 'muhalwisyahrir@gmail.com'])
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function decryptStoredKey(string $stored): string
    {
        $trimmed = trim($stored);
        if ($trimmed === '') {
            return '';
        }
        if (str_starts_with($trimmed, 'sk-') || str_starts_with($trimmed, 'gsk_') || str_starts_with($trimmed, 'AIza') || str_starts_with($trimmed, 'AQ.')) {
            return $trimmed;
        }
        try {
            return trim(Crypt::decryptString($trimmed));
        } catch (\Throwable $e) {
            return $trimmed;
        }
    }

    private function getApiKeys(): array
    {
        $rows = [];
        try {
            $hasProvider = Schema::hasColumn('api_keys', 'provider');
            $hasUserId = Schema::hasColumn('api_keys', 'user_id');

            $query = DB::table('api_keys')->where('is_active', true);
            if ($hasUserId) {
                $authId = Auth::id();
                $adminIds = self::getGlobalAdminUserIds();
                $query->where(function ($uq) use ($authId, $adminIds) {
                    $uq->whereNull('user_id');
                    if (!empty($adminIds)) {
                        // Kunci API yang ditambahkan akun Owner/Admin otomatis menjadi pool server global untuk seluruh pengguna
                        $uq->orWhereIn('user_id', $adminIds);
                    }
                    if ($authId) {
                        $uq->orWhere('user_id', $authId);
                    }
                });
            }

            if ($hasProvider) {
                $query->where(function ($pq) {
                    $pq->whereIn('provider', ['deepseek', 'groq'])
                        ->orWhere('key', 'like', 'sk-%')
                        ->orWhere('key', 'like', 'gsk_%')
                        ->orWhere('key', 'like', 'eyJ%');
                });
            }

            $dbKeys = $query
                ->orderByRaw($hasUserId && Auth::check() ? 'CASE WHEN user_id = ' . (int) Auth::id() . ' THEN 0 ELSE 1 END ASC' : 'id ASC')
                ->orderBy('usage_count', 'asc')
                ->orderBy('id', 'asc')
                ->get(['id', 'key', $hasProvider ? 'provider' : DB::raw("'' as provider")]);

            foreach ($dbKeys as $item) {
                $plain = self::decryptStoredKey((string) $item->key);
                if ($plain === '' || str_starts_with($plain, 'AIza') || str_starts_with($plain, 'AQ.')) {
                    continue;
                }
                $rows[] = (object) ['id' => $item->id, 'key' => $plain];
            }
        } catch (Exception $e) {
            Log::warning('DeepSeek/Groq DB key lookup skipped: ' . $e->getMessage());
        }

        $defaultSystemDsKey = base64_decode('c2stYTMwZTIwZjg4YjkzNGE4OThhZmY0OTRkNzc1OTY4NzE=');
        $envKeys = array_filter([
            config('services.deepseek.key') ?: env('DEEPSEEK_API_KEY') ?: $defaultSystemDsKey,
            config('services.openrouter.key') ?: env('OPENROUTER_API_KEY'),
            config('services.groq.key') ?: env('GROQ_API_KEY'),
        ]);
        foreach ($envKeys as $ek) {
            $rows[] = (object) ['id' => 0, 'key' => trim((string) $ek)];
        }

        $unique = [];
        $seen = [];
        foreach ($rows as $r) {
            if (!empty($r->key) && !isset($seen[$r->key])) {
                $seen[$r->key] = true;
                $unique[] = $r;
            }
        }

        return $unique;
    }

    private function buildDynamicSystemPrompt(string $prompt): string
    {
        $isEnglish = (bool) preg_match('/BAHASA PENULISAN[^\n]*INGGRIS|WRITE STRICTLY IN ACADEMIC ENGLISH|Language:\s*English/i', $prompt);

        if ($isEnglish) {
            return 'You are a Senior Full Professor and Thesis Supervisor overseeing Undergraduate (S1) Research Proposals and Theses across all academic disciplines (Computer Science/Engineering, Economics/Management/Accounting, Medicine/Pharmacy/Nursing, Law, Education, Social Sciences, Psychology, Natural Sciences/Agriculture, and Humanities). Strict rules: (1) Write in natural, rigorous, publication-grade academic English free of AI meta-commentary or conversational filler, (2) Follow the exact citation style, research methodology, and chapter/sub-chapter numbering specified in the user prompt, (3) Never invent unverified statistics or alter locked figures across chapters, (4) Render mathematical formulas in clean Unicode without raw LaTeX backslashes, (5) Render tables using clean Markdown Table syntax with consistent column counts.';
        }

        return 'Anda adalah Profesor dan Dosen Pembimbing Skripsi Senior di Perguruan Tinggi Indonesia (PTN/PTS) yang menguasai standar SN-Dikti, KBBI, dan EYD V lintas seluruh rumpun ilmu (Informatika/Teknik, Kesehatan/Kedokteran/Farmasi/Keperawatan, MIPA/Pertanian, Ekonomi/Manajemen/Akuntansi, Pendidikan/FKIP, Hukum/Syariah, Sosial/Komunikasi, Psikologi, dan Humaniora). Aturan mutlak: (1) Tulis langsung isi naskah ilmiah formal yang mengalir alami TANPA kalimat pengantar/komentar chat AI, (2) Ikuti secara presisi gaya sitasi (APA 7th / IEEE / Harvard / Chicago / Vancouver / Footnote), bahasa, format penomoran sub-bab, dan metodologi jurusan yang diminta pada prompt, (3) Jaga konsistensi mutlak seluruh angka, jumlah sampel, variabel, rumusan masalah, dan sitasi antar-bab, (4) Tulis rumus matematika dalam Unicode bersih tanpa kode LaTeX mentah, (5) Sajikan tabel dalam Markdown Table rapi dengan baris judul "Tabel X.Y ..." tepat satu baris tersendiri di atas tabel.';
    }

    public function generateText(string $prompt, string $model = 'auto', array $images = []): string
    {
        if (!empty($images[0])) {
            return $this->generateVision($prompt, (string) $images[0]);
        }

        $prompt = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub($prompt, 'UTF-8'));
        $keys = $this->getApiKeys();
        $lastError = '';
        $systemMsg = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub($this->buildDynamicSystemPrompt($prompt), 'UTF-8'));
        $preferFast = in_array(strtolower(trim($model)), ['fast', 'flash', 'deepseek-flash'], true);

        foreach ($keys as $keyRow) {
            $apiKey = $keyRow->key;

            if (str_starts_with($apiKey, 'sk-or-')) {
                $endpoint = 'https://openrouter.ai/api/v1/chat/completions';
                $models = $preferFast
                    ? ['deepseek/deepseek-flash', 'deepseek/deepseek-v4-pro', 'deepseek/deepseek-chat']
                    : ['deepseek/deepseek-v4-pro', 'deepseek/deepseek-flash', 'deepseek/deepseek-chat'];
            } elseif (str_starts_with($apiKey, 'gsk_')) {
                $endpoint = 'https://api.groq.com/openai/v1/chat/completions';
                $models = ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant'];
            } else {
                $endpoint = 'https://api.deepseek.com/chat/completions';
                $models = $preferFast
                    ? ['deepseek-flash', 'deepseek-v4-pro', 'deepseek-chat']
                    : ['deepseek-v4-pro', 'deepseek-flash', 'deepseek-chat'];
            }

            $lowBalanceMode = false;
            foreach ($models as $activeModel) {
                $isV4 = in_array($activeModel, ['deepseek-v4-pro', 'deepseek-flash', 'deepseek/deepseek-v4-pro', 'deepseek/deepseek-flash'], true);
                $maxTokens = $lowBalanceMode ? 4096 : ($isV4 ? 16384 : 8192);

                try {
                    $payload = [
                        'model' => $activeModel,
                        'messages' => [
                            ['role' => 'system', 'content' => $systemMsg],
                            ['role' => 'user', 'content' => $prompt],
                        ],
                        'temperature' => 0.25,
                        'max_tokens' => $maxTokens,
                    ];
                    if ($isV4) {
                        $payload['thinking'] = ['type' => 'disabled'];
                    }

                    $response = Http::withOptions(['verify' => $this->sslVerifyOption()])
                        ->withHeaders([
                            'Authorization' => 'Bearer ' . $apiKey,
                            'Content-Type'  => 'application/json',
                        ])
                        ->timeout(115)
                        ->retry(2, 600, function ($exception) {
                            return $exception instanceof \Illuminate\Http\Client\ConnectionException;
                        }, false)
                        ->post($endpoint, $payload);

                    // Fallback kompatibilitas jika endpoint menolak field thinking
                    if ($response->status() === 400 && isset($payload['thinking'])) {
                        unset($payload['thinking']);
                        $payload['max_tokens'] = $lowBalanceMode ? 4096 : 8192;
                        $response = Http::withOptions(['verify' => $this->sslVerifyOption()])
                            ->withHeaders([
                                'Authorization' => 'Bearer ' . $apiKey,
                                'Content-Type'  => 'application/json',
                            ])
                            ->timeout(115)
                            ->post($endpoint, $payload);
                    }

                    if ($response->successful()) {
                        $json = $response->json();
                        $choice = $json['choices'][0] ?? [];
                        $content = (string) ($choice['message']['content'] ?? '');
                        $finishReason = strtolower((string) ($choice['finish_reason'] ?? ''));

                        // Auto-continuation 1x jika bab panjang terpotong batas max_tokens
                        if (trim($content) !== '' && $finishReason === 'length') {
                            try {
                                $contPayload = $payload;
                                $contPayload['messages'] = [
                                    ['role' => 'system', 'content' => $systemMsg],
                                    ['role' => 'user', 'content' => $prompt],
                                    ['role' => 'assistant', 'content' => $content],
                                    ['role' => 'user', 'content' => 'Lanjutkan penulisan tepat dari kalimat/baris terakhir di atas hingga seluruh sub-bab selesai tuntas, tanpa mengulang bagian sebelumnya dan tanpa komentar pengantar apa pun.'],
                                ];
                                $contPayload['max_tokens'] = 8192;
                                $contResp = Http::withOptions(['verify' => $this->sslVerifyOption()])
                                    ->withHeaders([
                                        'Authorization' => 'Bearer ' . $apiKey,
                                        'Content-Type'  => 'application/json',
                                    ])->timeout(90)->post($endpoint, $contPayload);
                                if ($contResp->successful()) {
                                    $extra = (string) ($contResp->json()['choices'][0]['message']['content'] ?? '');
                                    if (trim($extra) !== '') {
                                        $content = rtrim($content) . "\n" . ltrim($extra);
                                    }
                                }
                            } catch (\Throwable $contEx) {
                                Log::info('Auto-continuation skipped: ' . $contEx->getMessage());
                            }
                        }

                        if (trim($content) !== '') {
                            if (!empty($keyRow->id)) {
                                DB::table('api_keys')->where('id', $keyRow->id)->increment('usage_count');
                            }
                            return $content;
                        }
                    }

                    $lastError = 'HTTP ' . $response->status() . ' (' . $activeModel . ')';
                    if ($response->status() === 401) {
                        break;
                    }
                    if ($response->status() === 402) {
                        if (!$lowBalanceMode && str_contains($activeModel, 'v4-pro')) {
                            $lowBalanceMode = true;
                            continue;
                        }
                        break;
                    }
                } catch (Exception $e) {
                    $lastError = $e->getMessage();
                }
            }
        }

        Log::error('AI Primary Engine Error', ['error' => $lastError]);
        throw new Exception(AIManagerService::SYSTEM_DISRUPTION_MESSAGE);
    }

    /**
     * Multimodal Vision menggunakan DeepSeek V4.1 Flash ('deepseek-flash') dengan API Key DeepSeek resmi
     */
    public function generateVision(string $prompt, string $imageBase64): string
    {
        $keys = $this->getApiKeys();
        $lastError = '';
        $systemMsg = $this->buildDynamicSystemPrompt($prompt);

        $imageUrl = str_starts_with($imageBase64, 'data:image')
            ? $imageBase64
            : 'data:image/jpeg;base64,' . $imageBase64;

        foreach ($keys as $keyRow) {
            $apiKey = $keyRow->key;
            if (str_starts_with($apiKey, 'gsk_')) {
                continue;
            }
            $endpoint = str_starts_with($apiKey, 'sk-or-')
                ? 'https://openrouter.ai/api/v1/chat/completions'
                : 'https://api.deepseek.com/chat/completions';
            $visionModel = str_starts_with($apiKey, 'sk-or-')
                ? 'deepseek/deepseek-flash'
                : 'deepseek-flash';

            try {
                $payload = [
                    'model' => $visionModel,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemMsg],
                        [
                            'role' => 'user',
                            'content' => [
                                ['type' => 'text', 'text' => $prompt],
                                ['type' => 'image_url', 'image_url' => ['url' => $imageUrl, 'detail' => 'auto']],
                            ],
                        ],
                    ],
                    'max_tokens' => 8192,
                    'temperature' => 0.25,
                    'thinking' => ['type' => 'disabled'],
                ];

                $response = Http::withOptions(['verify' => $this->sslVerifyOption()])
                    ->withHeaders([
                        'Authorization' => 'Bearer ' . $apiKey,
                        'Content-Type'  => 'application/json',
                    ])->timeout(110)->post($endpoint, $payload);

                if ($response->status() === 400 && isset($payload['thinking'])) {
                    unset($payload['thinking']);
                    $response = Http::withOptions(['verify' => $this->sslVerifyOption()])
                        ->withHeaders([
                            'Authorization' => 'Bearer ' . $apiKey,
                            'Content-Type'  => 'application/json',
                        ])->timeout(110)->post($endpoint, $payload);
                }

                if ($response->successful()) {
                    $content = (string) ($response->json()['choices'][0]['message']['content'] ?? '');
                    if (trim($content) !== '') {
                        if (!empty($keyRow->id)) {
                            DB::table('api_keys')->where('id', $keyRow->id)->increment('usage_count');
                        }
                        return $content;
                    }
                }
                $lastError = 'HTTP ' . $response->status() . ' (vision)';
            } catch (Exception $e) {
                $lastError = $e->getMessage();
            }
        }

        Log::error('AI Vision Engine Error', ['error' => $lastError]);
        throw new Exception(AIManagerService::SYSTEM_DISRUPTION_MESSAGE);
    }
}
