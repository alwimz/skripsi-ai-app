<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Log;

class AIManagerService
{
    public const SYSTEM_DISRUPTION_MESSAGE = 'Sistem sedang mengalami gangguan sementara. Silakan tunggu beberapa saat atau hubungi pengembang website.';

    protected GeminiService $gemini;
    protected GroqService $groq;

    public function __construct(
        GeminiService $gemini,
        GroqService $groq
    ) {
        $this->gemini = $gemini;
        $this->groq   = $groq;
    }

    public static function isSystemDisruptionMessage(string $msg): bool
    {
        $lower = mb_strtolower($msg);
        return str_contains($lower, 'sistem sedang mengalami gangguan')
            || str_contains($lower, 'hubungi pengembang website');
    }

    /**
     * Generate text dengan prioritas utama engine resmi, tanpa pernah membocorkan
     * nama provider, sisa kredit API, atau error teknis ke layar pengguna.
     */
    public function generateText(string $prompt, string $model = 'auto'): string
    {
        if ($model === 'gemini') {
            try {
                return $this->gemini->generateText($prompt);
            } catch (Exception $geminiEx) {
                Log::warning('Gemini gagal, beralih ke engine utama: ' . $geminiEx->getMessage());
                try {
                    return $this->groq->generateText($prompt);
                } catch (Exception $dsEx) {
                    throw new Exception(self::SYSTEM_DISRUPTION_MESSAGE);
                }
            }
        }

        try {
            return $this->groq->generateText($prompt, $model);
        } catch (Exception $dsEx) {
            Log::warning('Engine AI utama gagal, mencoba cadangan jika terkonfigurasi: ' . $dsEx->getMessage());
            try {
                return $this->gemini->generateText($prompt);
            } catch (Exception $geminiEx) {
                throw new Exception(self::SYSTEM_DISRUPTION_MESSAGE);
            }
        }
    }

    /**
     * Generate dengan dukungan Gambar (Revisi coretan dosen / soal bergambar)
     */
    public function generateWithImage(string $prompt, ?string $image = null, string $model = 'auto'): string
    {
        if ($image) {
            try {
                return $this->groq->generateVision($prompt, $image);
            } catch (Exception $dsVisionEx) {
                Log::warning('Vision utama gagal, mencoba Vision cadangan: ' . $dsVisionEx->getMessage());
                try {
                    return $this->gemini->generateVision($prompt, $image);
                } catch (Exception $geminiVisionEx) {
                    throw new Exception(self::SYSTEM_DISRUPTION_MESSAGE);
                }
            }
        }

        return $this->generateText($prompt, $model);
    }
}
