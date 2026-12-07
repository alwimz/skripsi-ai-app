<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Log;

class AIManagerService
{
    protected GeminiService $gemini;
    protected GroqService $groq;

    public function __construct(
        GeminiService $gemini,
        GroqService $groq
    ) {
        $this->gemini = $gemini;
        $this->groq   = $groq;
    }

    /**
     * Generate text dengan prioritas utama DeepSeek V4 Pro ('deepseek-v4-pro' -> 'deepseek-flash' -> 'deepseek-chat'),
     * tanpa membocorkan naskah pelanggan ke endpoint publik gratis pihak ketiga.
     */
    public function generateText(string $prompt, string $model = 'auto'): string
    {
        if ($model === 'gemini') {
            try {
                return $this->gemini->generateText($prompt);
            } catch (Exception $geminiEx) {
                Log::warning('Gemini gagal, beralih ke DeepSeek V4 Pro: ' . $geminiEx->getMessage());
                return $this->groq->generateText($prompt);
            }
        }

        try {
            return $this->groq->generateText($prompt, $model);
        } catch (Exception $dsEx) {
            Log::warning('DeepSeek utama gagal, mencoba cadangan Gemini jika terkonfigurasi: ' . $dsEx->getMessage());
            try {
                return $this->gemini->generateText($prompt);
            } catch (Exception $geminiEx) {
                throw $dsEx;
            }
        }
    }

    /**
     * Generate dengan dukungan Gambar (Revisi coretan dosen / soal bergambar)
     * Prioritas 1: DeepSeek V4.1 Flash Multimodal ('deepseek-flash') menggunakan API Key DeepSeek resmi!
     * Prioritas 2: Gemini Vision (jika tersedia)
     */
    public function generateWithImage(string $prompt, ?string $image = null, string $model = 'auto'): string
    {
        if ($image) {
            try {
                return $this->groq->generateVision($prompt, $image);
            } catch (Exception $dsVisionEx) {
                Log::warning('DeepSeek Flash Vision gagal, mencoba Gemini Vision: ' . $dsVisionEx->getMessage());
                try {
                    return $this->gemini->generateVision($prompt, $image);
                } catch (Exception $geminiVisionEx) {
                    throw new Exception('Gagal membaca lampiran gambar secara visual. Pastikan format gambar JPG/PNG jelas atau ketikkan isi poin revisi secara teks.');
                }
            }
        }

        return $this->generateText($prompt, $model);
    }
}
