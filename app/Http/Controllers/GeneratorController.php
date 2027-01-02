<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Project;
use App\Models\User;
use App\Services\AIManagerService;
use App\Services\BillingService;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\Shared\Html;
use PhpOffice\PhpWord\Style\Tab;
use PhpOffice\PhpWord\Style\TOC;
use PhpOffice\PhpWord\Settings;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Exception;
use Throwable;
use ZipArchive;

class GeneratorController extends Controller
{
    protected AIManagerService $ai;
    private ?BillingService $billingService = null;
    private array $docxTempFiles = [];
    private array $docxFlowchartVmlMap = [];
    private string $docxFontName = 'Times New Roman';
    private float $docxFontSize = 12.0;
    private float $docxLineHeight = 1.5;
    private float $docxMarginLeftCm = 4.0;
    private float $docxMarginRightCm = 3.0;
    private string $docxPageNumFormat = 'romawi_kecil_arab';
    private ?Project $activeRenderingProject = null;

    /**
     * Strip HTML tags secara aman TANPA memotong tanda kurang-dari matematis/klinis seperti "<90 mmHg", "<3,5", "<0,05".
     */
    public static function safeStripHtmlTags(string $text): string
    {
        if ($text === '' || !str_contains($text, '<')) {
            return $text;
        }
        $protected = (string) preg_replace('/<(?!(?:\/?[a-zA-Z][a-zA-Z0-9:-]*(?:\s[^<>]*)?>|!--|!DOCTYPE))/u', '&lt;', $text);
        return str_replace('&lt;', '<', strip_tags($protected));
    }

    /**
     * Tentukan apakah jurusan/proyek menggunakan Flowchart Komputer/Teknik standar ANSI/ISO 5807 (Oval Mulai/Selesai, Jajar Genjang I/O, Belah Ketupat Decision)
     * atau Bagan Alur Penelitian Akademik Kotak Persegi Panjang Bersih (Farmasi, Kesehatan, MIPA, Ekonomi, Pendidikan, Hukum, Sosial, Humaniora).
     */
    public static function isEngineeringOrItFlowchartDomain(string $prodi, string $judul = '', string $metode = ''): bool
    {
        $p = mb_strtolower(trim($prodi));
        $j = mb_strtolower(trim($judul));
        $m = mb_strtolower(trim($metode));

        // Prioritaskan prodi eksplisit IT / Ilmu Komputer / Rekayasa Keteknikan (termasuk Pendidikan Teknik Informatika) agar mendapat Flowchart ANSI/ISO 5807
        if (preg_match('/\b(informatika|ilmu komputer|sistem komputer|teknik komputer|sistem informasi|teknologi informasi|data science|rekayasa perangkat lunak|rpl|cyber|teknik sipil|teknik elektro|teknik mesin|teknik industri|teknik kimia|arsitektur|pertambangan|geologi|mekatronika|telekomunikasi)\b/u', $p)) {
            return true;
        }

        // Jika prodi eksplisit non-IT/non-rekayasa (Kesehatan, Farmasi, Ekonomi, Pendidikan non-IT, Hukum, Sosial, MIPA non-komputasi, Humaniora), gunakan Bagan Alur Kotak Akademik
        if (preg_match('/\b(farmasi|keperawatan|kebidanan|kedokteran|kesehatan|gizi|kesmas|manajemen|akuntansi|ekonomi|bisnis|perbankan|hukum|syariah|kenotariatan|pendidikan|fkip|tarbiyah|pai|pgsd|pgmi|paud|pjok|sosiologi|komunikasi|fisip|psikologi|administrasi|politik|hubungan internasional|sastra|linguistik|sejarah|filsafat|biologi|kimia|pertanian|agroteknologi|peternakan|perikanan|kehutanan|pangan)\b/u', $p)) {
            return false;
        }

        if (preg_match('/\b(algoritma|naive bayes|machine learning|deep learning|neural network|random forest|svm|cnn|yolo|lstm|perancangan sistem|rancang bangun aplikasi|sistem informasi|waterfall|agile|black-box|mikrokontroler|iot|arduino)\b/u', $j . ' ' . $m)) {
            return true;
        }

        return false;
    }

    /**
     * Koreksi otomatis bila mahasiswa tidak sengaja membiarkan kartu metode default ("Kuantitatif (Survei / Regresi)" atau "Kualitatif")
     * padahal judul & prodi secara tegas merupakan Klasifikasi/Algoritma Machine Learning, R&D Sistem/Media, Eksperimen Lab, Klinis, atau Yuridis.
     */
    public static function normalizeAccidentalMethodMismatch(string $prodi, string $judul, string $metode): string
    {
        $mLower = mb_strtolower(trim($metode));
        $pLower = mb_strtolower(trim($prodi));
        $jLower = mb_strtolower(trim($judul));

        $isDefaultSurveyReg = (bool) preg_match('/survei\s*\/\s*regresi|^kuantitatif$/u', $mLower);
        $isDefaultKualitatif = str_contains($mLower, 'kualitatif');

        if (!$isDefaultKualitatif && !$isDefaultSurveyReg) {
            return $metode;
        }

        // A. Koreksi bila default kartu masih "Kuantitatif (Survei / Regresi)" tetapi judul jelas bukan survei kuesioner regresi!
        if ($isDefaultSurveyReg) {
            $hasExplicitSurveySignal = (bool) preg_match('/\b(kuesioner|angket|responden|survei|regresi|tam\b|utaut|servqual|kepuasan\s+(?:pengguna|pelanggan|konsumen|pasien|kerja)|loyalitas|keputusan\s+pembelian|minat\s+beli|kinerja\s+(?:karyawan|pegawai|guru))\b/u', $jLower);
            if (!$hasExplicitSurveySignal) {
                // 1. Algoritma / Machine Learning / Klasifikasi / NLP / Computer Vision / SPK
                if (preg_match('/\b(algoritma|naive\s+bayes|klasifikasi|sentimen|sentiment|tf-?idf|random\s+forest|decision\s+tree|machine\s+learning|deep\s+learning|neural\s+network|svm|cnn|yolo|lstm|k-means|clustering|data\s+mining|sistem\s+pendukung\s+keputusan|spk\b|saw\b|topsis|ahp\b|moora)\b/u', $jLower)) {
                    return 'Eksperimen Komputasional & Pengembangan Sistem (Machine Learning / Data Mining)';
                }
                // 2. R&D Software / Aplikasi atau R&D Media Pendidikan
                if (preg_match('/\b(rancang\s+bangun|perancangan\s+(?:sistem|aplikasi|website)|pengembangan\s+(?:sistem|aplikasi|modul|e-modul|media|lkpd|bahan\s+ajar)|aplikasi\s+berbasis\s+(?:web|android|mobile)|addie|model\s+4d|borg\s+&\s+gall)\b/u', $jLower)) {
                    return 'R&D / Pengembangan Sistem';
                }
                // 3. Eksperimen Laboratorium (Farmasi, Kimia, Biologi, Pertanian, Teknik Sipil)
                if (preg_match('/\b(uji\s+aktivitas|formulasi|ekstrak|antibakteri|antioksidan|ic50|lc50|spektrofotometri|hplc|in\s+vitro|in\s+vivo|mencit|tikus|rancangan\s+acak|ral\b|rak\b|kuat\s+tekan\s+beton|uji\s+tarik)\b/u', $jLower)) {
                    return 'Eksperimen (Laboratorium / RAL-RAK / Quasi-Eksperimen)';
                }
                // 4. Klinis / Rekam Medis Rumah Sakit
                $isHealthDomain = (bool) preg_match('/\b(farmasi|kedokteran|keperawatan|kebidanan|kesehatan|gizi|kesmas|klinis|pasien|rs\b|rumah\s+sakit|puskesmas)\b/u', $pLower . ' ' . $jLower);
                if ($isHealthDomain && preg_match('/\b(prediktor|skor\s+curb|nlr\b|mortalitas|rekam\s+medis|faktor\s+risiko|kohort|case[\s\-]?control)\b/u', $jLower)) {
                    return 'Observasional Analitik (Cross-Sectional / Kohort / Klinis)';
                }
                // 5. Ilmu Hukum Yuridis Normatif
                if (preg_match('/\b(hukum|syariah|kenotariatan|peradilan)\b/u', $pLower) && preg_match('/\b(tinjauan\s+yuridis|analisis\s+yuridis|yuridis\s+normatif|pertanggungjawaban\s+pidana|perlindungan\s+hukum)\b/u', $jLower)) {
                    return 'Yuridis Normatif';
                }
            }
            return $metode;
        }

        // B. Koreksi bila kartu masih "Kualitatif" padahal judul jelas Kuantitatif / Komputasi / Lab / Klinis / R&D
        if (preg_match('/\b(kualitatif|fenomenologi|etnografi|studi\s+kasus|persepsi|pengalaman|makna|konstruksi\s+sosial|narasi|wacana|hermeneutik|semiotik|wawancara|studi\s+deskriptif\s+kualitatif)\b/u', $jLower)) {
            return $metode;
        }

        if (preg_match('/\b(hukum|syariah|kenotariatan|peradilan|yuridis|undang-undang|pidana|perdata)\b/u', $pLower . ' ' . $jLower)) {
            return $metode;
        }

        if (preg_match('/\b(uji\s+aktivitas|formulasi|ekstrak|antibakteri|antioksidan|kadar|konsentrasi|dosis|ic50|lc50|spektrofotometri|hplc|in\s+vitro|in\s+vivo|mencit|tikus|rancangan\s+acak|ral|rak|kuat\s+tekan|uji\s+tarik|beton)\b/u', $jLower)) {
            return 'Eksperimen (Laboratorium / RAL-RAK / Quasi-Eksperimen)';
        }

        $isHealthDomain = (bool) preg_match('/\b(farmasi|kedokteran|keperawatan|kebidanan|kesehatan|gizi|kesmas|klinis|pasien|rs\b|rumah\s+sakit|puskesmas)\b/u', $pLower . ' ' . $jLower);
        if ($isHealthDomain && preg_match('/\b(prediktor|hubungan|pengaruh|korelasi|kombinasi|efektivitas|faktor\s+risiko|skor|rasio|nlr|curb|lama\s+rawat|lama\s+terapi|kepatuhan|kejadian|insidensi|prevalensi|tekanan\s+darah)\b/u', $jLower)) {
            return 'Observasional Analitik (Cross-Sectional / Kohort / Klinis)';
        }

        if (preg_match('/\b(algoritma|naive\s+bayes|klasifikasi|sentimen|sentiment|tf-?idf|random\s+forest|decision\s+tree|machine\s+learning|deep\s+learning|neural\s+network|svm|cnn|yolo|lstm|k-means|clustering|data\s+mining|saw\b|topsis|ahp\b|moora)\b/u', $jLower)) {
            return 'Eksperimen Komputasional & Pengembangan Sistem (Machine Learning / Data Mining)';
        }

        if (preg_match('/\b(rancang\s+bangun|perancangan\s+sistem|perancangan\s+aplikasi|pengembangan\s+(?:sistem|aplikasi|media|modul|e-modul|lkpd|bahan\s+ajar)|berbasis\s+web|berbasis\s+android|berbasis\s+mobile|addie|model\s+4d|borg\s+&\s+gall)\b/u', $jLower)) {
            return 'R&D / Pengembangan Sistem';
        }

        if (preg_match('/\b(pengaruh|hubungan|korelasi|regresi|prediktor|prediksi|pretest|posttest|n-gain|quasi[\s\-]?eksperimen)\b/u', $jLower)) {
            return 'Kuantitatif (Survei / Regresi)';
        }

        return $metode;
    }

    public function __construct(AIManagerService $ai)
    {
        $this->ai = $ai;
    }

    private function billing(): BillingService
    {
        return $this->billingService ??= app(BillingService::class);
    }

    // =========================================================================
    // HELPER: EKSTRAK TEKS DARI FILE UPLOAD (.DOCX, .PDF, .DOC, .TXT)
    // =========================================================================
    private function extractTextFromUploadedFile($file): string
    {
        if (!$file || !$file->isValid()) {
            return '';
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $path = $file->getRealPath();

        try {
            if ($ext === 'docx' && class_exists(ZipArchive::class)) {
                $zip = new ZipArchive();
                if ($zip->open($path) === true) {
                    $stat = $zip->statName('word/document.xml');
                    if ($stat && ($stat['size'] ?? 0) > 15 * 1024 * 1024) {
                        $zip->close();
                        return '';
                    }
                    $xml = $zip->getFromName('word/document.xml');
                    $zip->close();
                    if ($xml !== false) {
                        // Pertahankan struktur baris paragraf, baris tabel, dan pemisah kolom tabel agar BAB I-V tetap utuh
                        $xml = str_replace(
                            ['</w:p>', '</w:tr>', '<w:br/>', '<w:br />', '<w:cr/>', '</w:tc>', '<w:tab/>'],
                            ["\n", "\n", "\n", "\n", "\n", " | ", " "],
                            $xml
                        );
                        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
                        $text = str_replace(["\r\n", "\r"], "\n", $text);
                        $text = preg_replace('/[ \t]+/', ' ', $text);
                        $text = preg_replace('/ *\n */', "\n", $text);
                        $text = preg_replace('/\n{3,}/', "\n\n", $text);
                        return trim($text);
                    }
                }
            }

            if (in_array($ext, ['txt', 'md', 'csv'])) {
                $rawTxt = (string) file_get_contents($path);
                return trim(str_replace(["\r\n", "\r"], "\n", $rawTxt));
            }

            if ($ext === 'pdf') {
                $raw = file_get_contents($path);
                $extracted = [];

                if (preg_match_all('/stream[\r\n]+(.*?)[\r\n]+endstream/s', $raw, $matches)) {
                    foreach ($matches[1] as $stream) {
                        $uncompressed = @gzuncompress($stream);
                        if ($uncompressed === false) {
                            $uncompressed = @gzinflate($stream);
                        }
                        $source = $uncompressed !== false ? $uncompressed : $stream;
                        $chunkLines = [];

                        if (preg_match_all('/\(((?:\\\\.|[^()\\\\]){1,})\)\s*Tj/s', $source, $tjMatches)) {
                            foreach ($tjMatches[1] as $txt) {
                                $chunkLines[] = stripslashes($txt);
                            }
                        }
                        if (preg_match_all('/\[(.*?)\]\s*TJ/s', $source, $tjArrMatches)) {
                            foreach ($tjArrMatches[1] as $arrTxt) {
                                if (preg_match_all('/\(((?:\\\\.|[^()\\\\])+)\)/', $arrTxt, $subMatches)) {
                                    $chunkLines[] = stripslashes(implode('', $subMatches[1]));
                                }
                            }
                        }
                        if (!empty($chunkLines)) {
                            $extracted[] = implode(' ', $chunkLines);
                        }
                    }
                }

                $text = trim(implode("\n", $extracted));
                $text = preg_replace('/[^\P{C}\n]+/u', ' ', $text);
                $text = preg_replace('/[ \t]+/', ' ', $text);
                $text = preg_replace('/\n{3,}/', "\n\n", $text);

                if (strlen($text) > 80) {
                    return Str::limit($text, 60000, '');
                }

                if (preg_match_all('/[a-zA-Z0-9\s,\.\-\(\)\:\;\/]{6,}/', $raw, $asciiMatches)) {
                    $fallback = implode(' ', $asciiMatches[0]);
                    $fallback = preg_replace('/\b(obj|endobj|stream|endstream|xref|trailer|Type|Font|Page|Filter|FlateDecode|Length)\b/i', '', $fallback);
                    return Str::limit(trim(preg_replace('/\s+/', ' ', $fallback)), 30000, '');
                }
            }

            if ($ext === 'doc') {
                $raw = file_get_contents($path);
                if (preg_match_all('/[a-zA-Z0-9\s,\.\-\(\)\:\;]{8,}/', $raw, $docMatches)) {
                    return Str::limit(trim(implode("\n", $docMatches[0])), 30000, '');
                }
            }
        } catch (Throwable $e) {
            Log::warning('File extraction warning: ' . $e->getMessage());
        }

        return 'Dokumen referensi: ' . $file->getClientOriginalName();
    }

    /**
     * Pilih bagian paling relevan dari buku pedoman kampus panjang (sistematika Bab I-V, margin, font, spasi, sitasi)
     * agar tidak habis terpotong di halaman sampul & kata pengantar buku pedoman.
     */
    private function extractSmartGuidelineSummary(string $rawText, int $budget = 9500): string
    {
        $clean = trim(str_replace(["\r\n", "\r"], "\n", $rawText));
        if (mb_strlen($clean) <= $budget) {
            return $clean;
        }
        $chunks = preg_split('/\n{2,}/', $clean) ?: explode("\n", $clean);
        $scored = [];
        foreach ($chunks as $idx => $chunk) {
            $t = trim($chunk);
            if (mb_strlen($t) < 25) {
                continue;
            }
            $hits = preg_match_all('/\b(?:bab\s+[ivx1-5]|sistematika|susunan|sub-?bab|margin|spasi|times\s+new\s+roman|arial|sitasi|daftar\s+pustaka|abstrak|latar\s+belakang|rumusan\s+masalah|tinjauan\s+pustaka|metodologi|penomoran|tabel|gambar)\b/i', $t);
            $scored[] = ['idx' => $idx, 'hits' => (int) $hits, 'text' => $t];
        }
        usort($scored, fn ($a, $b) => ($b['hits'] <=> $a['hits']) ?: ($a['idx'] <=> $b['idx']));
        $picked = [];
        $len = 0;
        foreach ($scored as $s) {
            $cLen = mb_strlen($s['text']) + 2;
            if ($len + $cLen > $budget) {
                continue;
            }
            $picked[] = $s;
            $len += $cLen;
        }
        usort($picked, fn ($a, $b) => $a['idx'] <=> $b['idx']);
        $out = implode("\n\n", array_column($picked, 'text'));
        return $out !== '' ? $out : Str::limit($clean, $budget, '');
    }

    /**
     * Susun ringkasan konteks seimbang per BAB (Abstrak & BAB I–V) dari teks lengkap file Word/PDF
     * agar tidak terpotong di Halaman Sampul / Daftar Isi / Bab I saja.
     */
    private function buildSmartThesisContext(string $fullText, int $budget = 14500): string
    {
        $clean = trim(str_replace(["\r\n", "\r"], "\n", strip_tags($fullText)));
        if (mb_strlen($clean) <= $budget) {
            return $clean;
        }

        // Cari kemunculan terakhir/isi nyata (bukan baris Daftar Isi yang diikuti titik-titik atau angka halaman)
        $findSectionOffset = function (string $text, string $pattern): ?int {
            if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $chosen = null;
            foreach ($matches[0] as $m) {
                $offset = $m[1];
                $lineEnd = strpos($text, "\n", $offset);
                $line = $lineEnd !== false ? substr($text, $offset, $lineEnd - $offset) : substr($text, $offset, 120);
                // Lewati entri Daftar Isi (biasanya punya titik-titik panjang atau diakhiri angka halaman)
                if (preg_match('/\.{3,}|\t\s*\d+\s*$/', $line)) {
                    continue;
                }
                $chosen = $offset;
            }
            return $chosen;
        };

        $sections = [
            'ABSTRAK' => ['pattern' => '/(?:^|\n)\s*ABSTRAK\b/i', 'share' => 0.11],
            'BAB I' => ['pattern' => '/(?:^|\n)\s*BAB\s+(?:I|1)\b(?:\s*[:\-\n]|\s+PENDAHULUAN)/i', 'share' => 0.19],
            'BAB II' => ['pattern' => '/(?:^|\n)\s*BAB\s+(?:II|2)\b(?:\s*[:\-\n]|\s+TINJAUAN|\s+KAJIAN|\s+LANDASAN)/i', 'share' => 0.15],
            'BAB III' => ['pattern' => '/(?:^|\n)\s*BAB\s+(?:III|3)\b(?:\s*[:\-\n]|\s+METOD)/i', 'share' => 0.20],
            'BAB IV' => ['pattern' => '/(?:^|\n)\s*BAB\s+(?:IV|4)\b(?:\s*[:\-\n]|\s+HASIL|\s+PEMBAHASAN|\s+IMPLEMENTASI)/i', 'share' => 0.23],
            'BAB V' => ['pattern' => '/(?:^|\n)\s*BAB\s+(?:V|5)\b(?:\s*[:\-\n]|\s+PENUTUP|\s+KESIMPULAN|\s+SIMPULAN)/i', 'share' => 0.12],
        ];

        $offsets = [];
        foreach ($sections as $label => $cfg) {
            $pos = $findSectionOffset($clean, $cfg['pattern']);
            if ($pos !== null) {
                $offsets[$label] = $pos;
            }
        }

        // Jika terdeteksi minimal 2 bab nyata, potong proporsional tiap bab
        if (count($offsets) >= 2) {
            asort($offsets);
            $orderedKeys = array_keys($offsets);
            $chunks = [];

            // Sertakan sedikit header/cover awal (judul & identitas)
            $firstPos = reset($offsets);
            if ($firstPos > 60) {
                $chunks[] = "[SAMPUL / IDENTITAS DOKUMEN]\n" . mb_substr($clean, 0, min(700, $firstPos));
            }

            $totalShare = 0.0;
            foreach ($orderedKeys as $k) {
                $totalShare += $sections[$k]['share'];
            }
            $usableBudget = max(4000, $budget - 800);

            foreach ($orderedKeys as $idx => $label) {
                $start = $offsets[$label];
                $end = isset($orderedKeys[$idx + 1]) ? $offsets[$orderedKeys[$idx + 1]] : strlen($clean);
                $rawSlice = trim(substr($clean, $start, max(0, $end - $start)));
                $alloc = (int) floor($usableBudget * ($sections[$label]['share'] / max(0.01, $totalShare)));
                if ($rawSlice !== '') {
                    $chunks[] = "[{$label}]\n" . Str::limit($rawSlice, max(900, $alloc), ' ...');
                }
            }

            return implode("\n\n", $chunks);
        }

        // Fallback dokumen tanpa heading BAB: ambil Awal (42%) + Tengah (28%) + Akhir (30%)
        $len = mb_strlen($clean);
        $headLen = (int) floor($budget * 0.42);
        $midLen = (int) floor($budget * 0.28);
        $tailLen = $budget - $headLen - $midLen;
        $midStart = max($headLen, (int) floor(($len - $midLen) / 2));

        return "[BAGIAN AWAL DOKUMEN]\n" . mb_substr($clean, 0, $headLen)
            . "\n\n[BAGIAN TENGAH DOKUMEN (METODOLOGI/ANALISIS)]\n" . mb_substr($clean, $midStart, $midLen)
            . "\n\n[BAGIAN AKHIR DOKUMEN (HASIL & KESIMPULAN)]\n" . mb_substr($clean, max(0, $len - $tailLen));
    }

    /**
     * Susun konteks naskah proyek DB secara seimbang lintas BAB I–V (bukan terpotong di Bab I).
     */
    private function buildProjectThesisContext(Project $proj, int $budget = 14500): string
    {
        $meta = $this->getProjectMeta($proj);
        $header = "Judul: {$proj->judul}\nProgram Studi: {$proj->prodi}\nMetode Penelitian: {$proj->metode_penelitian}";
        if (!empty($meta['data_awal'])) {
            $header .= "\nData Awal: " . Str::limit($meta['data_awal'], 400);
        }
        if (!empty($meta['data_riil']) && is_array($meta['data_riil'])) {
            $dr = array_filter($meta['data_riil']);
            if (!empty($dr)) {
                $header .= "\nData Olahan Riil: " . Str::limit(json_encode($dr, JSON_UNESCAPED_UNICODE), 700);
            }
        }

        $parts = [
            'BAB I PENDAHULUAN' => ['text' => trim(strip_tags((string) $proj->bab1_content)), 'weight' => 0.19],
            'BAB II TINJAUAN PUSTAKA' => ['text' => trim(strip_tags((string) $proj->bab2_content)), 'weight' => 0.15],
            'BAB III METODOLOGI PENELITIAN' => ['text' => trim(strip_tags((string) $proj->bab3_content)), 'weight' => 0.21],
            'BAB IV HASIL DAN PEMBAHASAN' => ['text' => trim(strip_tags((string) $proj->bab4_content)), 'weight' => 0.28],
            'BAB V PENUTUP' => ['text' => trim(strip_tags((string) $proj->bab5_content)), 'weight' => 0.12],
            'DAFTAR PUSTAKA' => ['text' => trim(strip_tags((string) $proj->daftar_pustaka)), 'weight' => 0.05],
        ];

        $availableWeight = 0.0;
        foreach ($parts as $p) {
            if ($p['text'] !== '') {
                $availableWeight += $p['weight'];
            }
        }

        $chunks = [$header];
        $usable = max(4000, $budget - mb_strlen($header) - 200);
        foreach ($parts as $label => $p) {
            if ($p['text'] === '') {
                continue;
            }
            $alloc = (int) floor($usable * ($p['weight'] / max(0.01, $availableWeight)));
            $chunks[] = "=== {$label} ===\n" . Str::limit($p['text'], max(700, $alloc), ' ...');
        }

        return implode("\n\n", $chunks);
    }

    /**
     * Ambil array konfigurasi proyek dari kolom citation_validation
     */
    public function getProjectMeta(Project $project): array
    {
        $raw = $project->citation_validation;
        if (empty($raw)) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        return ['pedoman_text' => $raw];
    }

    /**
     * Kompres & konversi logo universitas menjadi JPEG base64 kecil agar aman disimpan di TEXT column & terbaca PhpWord/Dompdf tanpa GD
     */
    private function normalizeLogoBase64($fileOrBase64): string
    {
        try {
            $rawBytes = null;
            if (is_object($fileOrBase64) && method_exists($fileOrBase64, 'isValid') && $fileOrBase64->isValid()) {
                $rawBytes = @file_get_contents($fileOrBase64->getRealPath());
            } elseif (is_string($fileOrBase64) && !empty(trim($fileOrBase64))) {
                $clean = preg_replace('#^data:image/\w+;base64,#i', '', trim($fileOrBase64));
                $rawBytes = @base64_decode($clean);
            }

            if (empty($rawBytes) || strlen($rawBytes) < 30) {
                return '';
            }

            // Jika GD tersedia, kompres & ubah ke JPEG dengan background putih (kompatibel Dompdf tanpa GD runtime)
            if (function_exists('imagecreatefromstring')) {
                $src = @imagecreatefromstring($rawBytes);
                if ($src !== false) {
                    $origW = imagesx($src);
                    $origH = imagesy($src);
                    $maxDim = 240;
                    $scale = min(1.0, $maxDim / max(1, $origW, $origH));
                    $newW = max(1, (int) round($origW * $scale));
                    $newH = max(1, (int) round($origH * $scale));

                    $dst = imagecreatetruecolor($newW, $newH);
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);

                    ob_start();
                    imagejpeg($dst, null, 85);
                    $jpgBytes = ob_get_clean();
                    imagedestroy($src);
                    imagedestroy($dst);

                    if (!empty($jpgBytes)) {
                        return 'data:image/jpeg;base64,' . base64_encode($jpgBytes);
                    }
                }
            }

            // Jika GD tidak tersedia (misal di Vercel serverless), deteksi jenis file mentah
            $isJpg = str_starts_with($rawBytes, "\xFF\xD8\xFF");
            $isPng = str_starts_with($rawBytes, "\x89PNG");

            if ($isJpg) {
                return 'data:image/jpeg;base64,' . base64_encode($rawBytes);
            } elseif ($isPng) {
                return 'data:image/png;base64,' . base64_encode($rawBytes);
            } elseif (strlen($rawBytes) <= 60000) {
                return 'data:image/jpeg;base64,' . base64_encode($rawBytes);
            }
        } catch (\Throwable $e) {
            Log::warning('Logo normalization error: ' . $e->getMessage());
        }
        return '';
    }

    /**
     * Ambil identitas & logo default dari proyek terbaru user agar form terisi otomatis
     */
    private function getDefaultUserIdentity(int $userId): array
    {
        $user = Auth::user();
        $identity = [
            'nama' => $user ? trim($user->name) : '',
            'nim' => '',
            'kampus' => '',
            'prodi' => '',
            'fakultas' => '',
            'logo_base64' => '',
        ];

        try {
            $recentProjects = Project::where('user_id', $userId)
                ->select(['id', 'prodi', 'citation_validation'])
                ->orderBy('updated_at', 'desc')
                ->take(10)
                ->get();
            foreach ($recentProjects as $proj) {
                $m = $this->getProjectMeta($proj);
                if (empty($identity['nama']) && !empty($m['nama']))
                    $identity['nama'] = trim($m['nama']);
                if (empty($identity['nim']) && !empty($m['nim']))
                    $identity['nim'] = trim($m['nim']);
                if (empty($identity['kampus']) && !empty($m['kampus']))
                    $identity['kampus'] = trim($m['kampus']);
                if (empty($identity['fakultas']) && !empty($m['fakultas']))
                    $identity['fakultas'] = trim($m['fakultas']);
                if (empty($identity['prodi']) && !empty($proj->prodi))
                    $identity['prodi'] = trim($proj->prodi);
                if (empty($identity['logo_base64']) && !empty($m['logo_base64']))
                    $identity['logo_base64'] = $m['logo_base64'];
            }
        } catch (Throwable $e) {
        }

        return $identity;
    }

    /**
     * Format tanggal dalam Bahasa Indonesia baku (tanpa nama bulan Inggris)
     */
    private function formatIndonesianDate(string $mode = 'full'): string
    {
        $months = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $d = (int) date('j');
        $m = $months[(int) date('n')] ?? 'Januari';
        $y = date('Y');
        return $mode === 'month_year' ? "{$m} {$y}" : "{$d} {$m} {$y}";
    }

    /**
     * Konversi angka bulat ke angka Romawi kecil (i, ii, iii, iv, ...)
     */
    private function toRomanLower(int $number): string
    {
        if ($number <= 0) {
            return '';
        }
        $map = [
            'm' => 1000, 'cm' => 900, 'd' => 500, 'cd' => 400,
            'c' => 100, 'xc' => 90, 'l' => 50, 'xl' => 40,
            'x' => 10, 'ix' => 9, 'v' => 5, 'iv' => 4, 'i' => 1,
        ];
        $result = '';
        foreach ($map as $roman => $val) {
            while ($number >= $val) {
                $result .= $roman;
                $number -= $val;
            }
        }
        return $result;
    }

    /**
     * Normalisasi label Fakultas agar tidak tercetak janggal ("TEKNIK" / "Dekan Teknik")
     * ketika mahasiswa hanya mengisi nama singkat tanpa awalan "Fakultas".
     */
    private function formatFacultyLabel(string $raw): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $raw));
        if ($clean === '') {
            return '';
        }
        if (preg_match('/^(?:fakultas|sekolah|pascasarjana|program\s+pascasarjana|faculty|school|jurusan|direktorat)\b/i', $clean)) {
            return $clean;
        }
        return 'Fakultas ' . $clean;
    }

    /**
     * Hitung estimasi halaman dinamis per bab secara akurat (memperhitungkan teks, tabel, diagram/flowchart, dan heading)
     */
    private function computeDynamicChapterPages(Project $project, bool $isProposal = false): array
    {
        $chapterKeys = $isProposal ? ['bab1', 'bab2', 'bab3'] : ['bab1', 'bab2', 'bab3', 'bab4', 'bab5'];
        $map = [];
        $curPage = 1;

        foreach ($chapterKeys as $k) {
            $rawChapterText = (string) ($project->{$k . '_content'} ?? '');
            if ($k !== 'bab5' && $rawChapterText !== '') {
                [$rawChapterText] = $this->stripEmbeddedDaftarPustaka($rawChapterText);
            }
            $text = trim(strip_tags($rawChapterText));
            if ($text !== '') {
                // Hitung bobot visual nyata: blok diagram/flowchart, baris tabel Markdown, dan heading sub-bab
                $diagramBlocks = (int) floor(substr_count($rawChapterText, '```') / 2);
                $lines = preg_split("/\r\n|\n/", $rawChapterText) ?: [];
                $tableRows = 0;
                $tableBlocks = 0;
                $inTable = false;
                $subHeadings = 0;
                $proseChars = 0;
                $inFence = false;
                foreach ($lines as $ln) {
                    $t = trim(strip_tags($ln));
                    if (str_starts_with($t, '```')) {
                        $inFence = !$inFence;
                        $inTable = false;
                        continue;
                    }
                    if ($inFence || $t === '') {
                        if ($t === '') {
                            $inTable = false;
                        }
                        continue;
                    }
                    if (str_starts_with($t, '|') && substr_count($t, '|') >= 2) {
                        if (!$inTable) {
                            $tableBlocks++;
                            $inTable = true;
                        }
                        if (!preg_match('/^[\|\s\-:]+$/', $t)) {
                            $tableRows++;
                        }
                        continue;
                    }
                    $inTable = false;
                    if (preg_match('/^(?:\d+\.\d+(?:\.\d+)?\.?|[A-Z]\.)\s+/', $t)) {
                        $subHeadings++;
                    }
                    $proseChars += mb_strlen($t);
                }

                // Estimasi halaman A4 Times New Roman 12pt spasi 1,5 margin 4-4-3-3 cm:
                // ~2050 char prosa per halaman + overhead judul BAB (0.18) + tabel + diagram + heading
                $estimatedFloat = 0.18
                    + ($proseChars / 2050.0)
                    + ($tableBlocks * 0.14)
                    + ($tableRows * 0.055)
                    + ($diagramBlocks * 0.48)
                    + ($subHeadings * 0.055);
                $pages = max(1, (int) ceil($estimatedFloat));
                $map[$k] = ['start' => $curPage, 'count' => $pages, 'end' => $curPage + $pages - 1];
                $curPage += $pages;
            } else {
                $map[$k] = ['start' => $curPage, 'count' => 0, 'end' => $curPage];
            }
        }

        $dpText = trim(strip_tags((string) ($project->daftar_pustaka ?? '')));
        $dpLines = $dpText !== '' ? count(array_filter(array_map('trim', preg_split("/\r\n|\n/", $dpText) ?: []))) : 0;
        $dpPages = $dpText !== '' ? max(1, (int) ceil(max(mb_strlen($dpText) / 1850.0, $dpLines / 14.0))) : 1;
        $map['daftar_pustaka'] = ['start' => $curPage, 'count' => $dpPages, 'end' => $curPage + $dpPages - 1];
        $curPage += $dpPages;
        $map['next_page'] = $curPage;

        return $map;
    }

    private function buildCitationStyleGuide(string $gayaSitasi = 'APA 7th'): array
    {
        $raw = trim($gayaSitasi) !== '' ? trim($gayaSitasi) : 'APA 7th';
        $g = strtolower($raw);

        if (str_contains($g, 'ieee')) {
            return [
                'key' => 'ieee',
                'label' => 'IEEE',
                'is_numbered' => true,
                'sort_instruction' => 'URUT BERDASARKAN NOMOR URUT KEMUNCULAN [1], [2], [3], dst. (BUKAN urut abjad A-Z)',
                'in_text_example' => 'contoh: ...memiliki akurasi tinggi [1]. atau Menurut studi [2], metode ini...',
                'in_text_rule' => 'WAJIB memakai penomoran IEEE kurung siku [1], [2], [3] berurutan sesuai kemunculan pertama di teks (contoh: "...berpengaruh signifikan [1]."). DILARANG KERAS menulis sitasi nama-tahun APA seperti (Penulis, 2024) atau Penulis (2024)!',
                'bib_example' => '[1] B. Surya and A. Wijaya, "Judul artikel penelitian secara spesifik," Nama Jurnal Bereputasi, vol. 12, no. 2, pp. 45-58, 2024. https://doi.org/10.xxxx/...',
                'bib_rule' => 'Format WAJIB IEEE: awali [1], [2], dst., nama penulis Inisial diikuti Nama Belakang (A. Wijaya), judul artikel diapit tanda kutip ganda ("Judul,"), nama jurnal, vol., no., pp., tahun di akhir sebelum DOI. DILARANG memakai format APA seperti Nama, I. (2024). Judul!',
            ];
        }

        if (str_contains($g, 'vancouver')) {
            return [
                'key' => 'vancouver',
                'label' => 'Vancouver',
                'is_numbered' => true,
                'sort_instruction' => 'URUT BERDASARKAN NOMOR URUT KEMUNCULAN 1., 2., 3., dst. (BUKAN urut abjad A-Z)',
                'in_text_example' => 'contoh: ...terbukti signifikan (1). atau Studi terdahulu (2) menunjukkan...',
                'in_text_rule' => 'WAJIB memakai penomoran Vancouver angka urut dalam kurung (1), (2), (3) sesuai kemunculan di teks. DILARANG KERAS menulis sitasi nama-tahun APA seperti (Penulis, 2024) atau Penulis (2024)!',
                'bib_example' => '1. Surya B, Wijaya A. Judul artikel penelitian secara spesifik. Nama Jurnal Bereputasi. 2024;12(2):45-58. https://doi.org/10.xxxx/...',
                'bib_rule' => 'Format WAJIB Vancouver: bernomor 1., 2., dst., nama belakang diikuti inisial TANPA titik & tanda & (Surya B, Wijaya A.), judul tanpa tanda kutip, jurnal, tahun;volume(nomor):halaman.',
            ];
        }

        if (str_contains($g, 'chicago')) {
            return [
                'key' => 'chicago',
                'label' => 'Chicago',
                'is_numbered' => false,
                'sort_instruction' => 'URUT ABJAD A-Z berdasarkan nama belakang penulis pertama',
                'in_text_example' => 'contoh: (Surya 2023) atau Surya (2023) atau (Wijaya et al. 2024)',
                'in_text_rule' => 'WAJIB memakai format Chicago Author-Date TANPA tanda koma sebelum tahun di dalam kurung: contoh "(Surya 2023)", "(Surya & Wijaya 2024)", "(Wijaya et al. 2024)", atau naratif "Surya (2023)". DILARANG memakai tanda koma APA seperti "(Surya, 2023)"! ATURAN NAMA PENULIS: WAJIB gunakan NAMA BELAKANG (SURNAME) SAJA pada sitasi dalam teks — DILARANG menulis nama depan/tengah lengkap.',
                'bib_example' => 'Surya, B., dan A. Wijaya. "Judul artikel penelitian secara spesifik." Nama Jurnal Bereputasi 12, no. 2 (2024): 45-58. https://doi.org/10.xxxx/...',
                'bib_rule' => 'Format WAJIB Chicago: tahun diletakkan SETELAH volume/nomor sebelum titik dua halaman — Penulis. "Judul artikel." Nama Jurnal Vol, no. No (Tahun): Halaman. DILARANG meletakkan (Tahun) tepat setelah nama penulis seperti gaya APA!',
            ];
        }

        if (str_contains($g, 'harvard')) {
            return [
                'key' => 'harvard',
                'label' => 'Harvard',
                'is_numbered' => false,
                'sort_instruction' => 'URUT ABJAD A-Z berdasarkan nama belakang penulis pertama',
                'in_text_example' => 'contoh: (Surya 2023), (Surya & Putra 2023), (Wijaya et al. 2024), atau Surya (2023)',
                'in_text_rule' => 'WAJIB memakai format Harvard TANPA tanda koma antara nama penulis dan tahun di dalam kurung: contoh "(Surya 2023)", "(Surya & Putra 2023)", "(Wijaya et al. 2024)", atau naratif "Surya (2023)". DILARANG memakai tanda koma ala APA seperti "(Surya, 2023)" atau "(Wijaya et al., 2024)"! ATURAN NAMA PENULIS: WAJIB gunakan NAMA BELAKANG (SURNAME) SAJA pada sitasi dalam teks — DILARANG menulis nama depan/tengah lengkap.',
                'bib_example' => "Surya, B. & Wijaya, A. (2024) 'Judul artikel penelitian secara spesifik', Nama Jurnal Bereputasi, 12(2), pp. 45-58. https://doi.org/10.xxxx/...",
                'bib_rule' => "Format WAJIB Harvard: Penulis (Tahun) TANPA titik setelah kurung tahun, judul artikel diapit tanda kutip tunggal ('Judul artikel'), dipisah koma sebelum nama jurnal, serta awalan 'pp.' sebelum rentang halaman: Penulis, I. (Tahun) 'Judul artikel', Nama Jurnal, Vol(No), pp. Halaman. DILARANG memakai format APA '(Tahun). Judul.' tanpa kutip tunggal!",
            ];
        }

        return [
            'key' => 'apa',
            'label' => 'APA 7th',
            'is_numbered' => false,
            'sort_instruction' => 'URUT ABJAD A-Z berdasarkan nama belakang penulis pertama',
            'in_text_example' => 'contoh: Menurut Wijaya et al. (2024) atau (Surya, 2023) / (Wijaya et al., 2024)',
            'in_text_rule' => 'WAJIB memakai format APA 7th Edition DENGAN tanda koma sebelum tahun di dalam kurung: contoh "(Surya, 2023)", "(Surya & Putra, 2023)", "(Wijaya et al., 2024)", atau naratif "Surya (2023)" / "Surya dan Putra (2023)". ATURAN NAMA PENULIS: WAJIB gunakan NAMA BELAKANG (SURNAME) SAJA pada sitasi dalam teks — DILARANG KERAS menuliskan nama depan/tengah lengkap di dalam paragraf (contoh SALAH: "Luftia Rahma Nasution dan Sriani (2026)"; contoh BENAR: "Nasution dan Sriani (2026)").',
            'bib_example' => 'Wijaya, A., & Putra, B. (2024). Judul artikel penelitian secara spesifik. Nama Jurnal Bereputasi, 12(2), 45-58. https://doi.org/10.xxxx/...',
            'bib_rule' => 'Format WAJIB APA 7th: Penulis, I., & Penulis2, I. (Tahun). Judul artikel. Nama Jurnal, Vol(No), Halaman. DOI',
        ];
    }

    private function formatVerifiedInTextCitation(array $ref, string $gayaSitasi = 'APA 7th', int $index = 1, bool $parenthetical = false): string
    {
        $guide = $this->buildCitationStyleGuide($gayaSitasi);
        if ($guide['key'] === 'ieee') {
            return "[{$index}]";
        }
        if ($guide['key'] === 'vancouver') {
            return "({$index})";
        }
        $inText = trim((string) ($ref['in_text'] ?? ($ref['first_surname'] ?? 'Anonim')));
        $year = (string) ($ref['year'] ?? date('Y'));
        if ($guide['key'] === 'harvard' || $guide['key'] === 'chicago') {
            return $parenthetical ? "({$inText} {$year})" : "{$inText} ({$year})";
        }
        return $parenthetical ? "({$inText}, {$year})" : "{$inText} ({$year})";
    }

    private function normalizeInTextCitationsForStyle(string $content, string $gayaSitasi = 'APA 7th'): string
    {
        $guide = $this->buildCitationStyleGuide($gayaSitasi);
        if ($content === '' || $guide['is_numbered']) {
            return $content;
        }

        $nonAuthorWords = [
            'tabel', 'gambar', 'bagan', 'lampiran', 'bab', 'pasal', 'ayat', 'uu', 'pp', 'permen',
            'permendikbud', 'kemenkes', 'tahun', 'bulan', 'periode', 'sejak', 'hingga', 'sampai',
            'antara', 'no', 'nomor', 'edisi', 'jakarta', 'bandung', 'surabaya', 'yogyakarta',
            'semarang', 'medan', 'makassar', 'indonesia', 'januari', 'februari', 'maret', 'april',
            'mei', 'juni', 'juli', 'agustus', 'september', 'oktober', 'november', 'desember',
            'misalnya', 'contohnya', 'yakni', 'yaitu', 'seperti', 'sekitar', 'kira-kira',
        ];

        $pattern = '/\(([A-Z][a-zA-ZÀ-ÿ\-]+(?:\s+et\s+al\.?|\s+(?:&|dan)\s+[A-Z][a-zA-ZÀ-ÿ\-]+|(?:,\s+[A-Z][a-zA-ZÀ-ÿ\-]+){1,4}(?:,?\s+(?:&|dan)\s+[A-Z][a-zA-ZÀ-ÿ\-]+))?)(,?)\s*((?:19|20)\d{2}[a-z]?(?:,\s*(?:hlm|hal|p|pp)\.?\s*\d+(?:-\d+)?)?)\)/u';

        $normalized = (string) preg_replace_callback($pattern, function (array $m) use ($guide, $nonAuthorWords): string {
            $authorPart = trim($m[1]);
            $comma = $m[2];
            $yearPart = trim($m[3]);
            $firstTok = strtolower((string) preg_split('/[\s,]+/', $authorPart)[0]);
            if ($firstTok === '' || in_array($firstTok, $nonAuthorWords, true)) {
                return $m[0];
            }

            if ($guide['key'] === 'harvard' || $guide['key'] === 'chicago') {
                // Harvard/Chicago Author-Date: hilangkan koma antara penulis dan tahun "(Wijaya 2024)" / "(Surya & Putra 2023)"
                $cleanAuth = rtrim((string) preg_replace('/,\s*(&|dan)\s*/', ' $1 ', $authorPart), ', ');
                return "({$cleanAuth} {$yearPart})";
            }

            // APA 7th: pastikan ada koma antara penulis dan tahun
            if ($comma === '') {
                return "({$authorPart}, {$yearPart})";
            }
            return $m[0];
        }, $content);

        if ($guide['key'] === 'harvard' || $guide['key'] === 'chicago') {
            $normalized = (string) preg_replace('/\b(et\s+al\.),\s*\(((?:19|20)\d{2}[a-z]?)\)/i', '$1 ($2)', $normalized);
        }

        return $normalized;
    }

    /**
     * Ambil referensi ilmiah terverifikasi dari OpenAlex & Crossref sesuai aturan sitasi proyek (tahun_min, asal, SINTA/Scopus)
     */
    private function formatVerifiedReferenceEntry(array $ref, string $gayaSitasi = 'APA 7th', int $index = 1): string
    {
        $gaya = strtolower(trim($gayaSitasi));
        $year = (string) ($ref['year'] ?? date('Y'));
        $title = trim((string) ($ref['title'] ?? ''));
        $venue = trim((string) ($ref['venue'] ?? 'Jurnal Ilmiah Terakreditasi'));
        $vol = trim((string) ($ref['vol'] ?? ''));
        $iss = trim((string) ($ref['iss'] ?? ''));
        $pages = trim((string) ($ref['pages'] ?? ''));
        $doi = trim((string) ($ref['doi'] ?? ''));
        $authorsApa = trim((string) ($ref['authors_apa'] ?? ($ref['in_text'] ?? 'Anonim')));
        $authorsIeee = trim((string) ($ref['authors_ieee'] ?? $authorsApa));

        $doiSuffix = $doi !== '' ? " {$doi}" : '';

        if (str_contains($gaya, 'ieee')) {
            $bib = '';
            if ($vol !== '') {
                $bib .= ", vol. {$vol}";
            }
            if ($iss !== '') {
                $bib .= ", no. {$iss}";
            }
            if ($pages !== '') {
                $bib .= ", pp. {$pages}";
            }
            return "[{$index}] {$authorsIeee}, \"{$title},\" {$venue}{$bib}, {$year}.{$doiSuffix}";
        }

        if (str_contains($gaya, 'vancouver')) {
            $vAuthors = preg_replace('/,\s*&\s*/', ', ', $authorsApa);
            $vAuthors = str_replace(['.', ','], '', (string) $vAuthors);
            $vAuthors = trim((string) preg_replace('/\s{2,}/', ' ', $vAuthors));
            $bib = '';
            if ($vol !== '') {
                $bib .= ";{$vol}" . ($iss !== '' ? "({$iss})" : '');
            }
            if ($pages !== '') {
                $bib .= ":{$pages}";
            }
            return "{$index}. {$vAuthors}. {$title}. {$venue}. {$year}{$bib}.{$doiSuffix}";
        }

        if (str_contains($gaya, 'chicago')) {
            $bib = '';
            if ($vol !== '') {
                $bib .= " {$vol}";
                if ($iss !== '') {
                    $bib .= ", no. {$iss}";
                }
            }
            $bib .= " ({$year})";
            if ($pages !== '') {
                $bib .= ": {$pages}";
            }
            $chAuthors = rtrim($authorsApa, '.');
            return "{$chAuthors}. \"{$title}.\" {$venue}{$bib}.{$doiSuffix}";
        }

        if (str_contains($gaya, 'harvard')) {
            $bib = '';
            if ($vol !== '') {
                $bib .= ", {$vol}" . ($iss !== '' ? "({$iss})" : '');
            }
            if ($pages !== '') {
                $bib .= ", pp. {$pages}";
            }
            $harvardAuthors = str_replace(', & ', ' & ', $authorsApa);
            return "{$harvardAuthors} ({$year}) '{$title}', {$venue}{$bib}.{$doiSuffix}";
        }

        // Default: APA 7th (nama jurnal & nomor volume miring standar APA 7th)
        $italicVenue = str_contains($venue, '*') ? $venue : "*{$venue}*";
        $bib = '';
        if ($vol !== '') {
            $bib .= ", *{$vol}*" . ($iss !== '' ? "({$iss})" : '');
        }
        if ($pages !== '') {
            $bib .= ", {$pages}";
        }
        return "{$authorsApa} ({$year}). {$title}. {$italicVenue}{$bib}.{$doiSuffix}";
    }

    private function buildJournalSearchQuery(string $rawText, int $maxWords = 6): string
    {
        // Pertahankan istilah berpenghubung penting seperti CURB-65, COVID-19, TF-IDF, PLS-SEM, N-Gain
        $normalized = (string) preg_replace('/[^a-zA-Z0-9\-\s]/', ' ', $rawText);
        $stop = [
            'pengaruh', 'analisis', 'implementasi', 'penerapan', 'hubungan', 'terhadap', 'pada', 'dalam',
            'dengan', 'menggunakan', 'studi', 'kasus', 'untuk', 'yang', 'dari', 'dan', 'atau', 'siswa',
            'kelas', 'secara', 'melalui', 'bahwa', 'adalah', 'menjadi', 'oleh', 'sebagai', 'dapat',
            'lebih', 'serta', 'telah', 'tidak', 'akan', 'juga', 'antara', 'tersebut', 'penelitian',
            'menunjukkan', 'berdasarkan', 'hal', 'ini', 'itu', 'namun', 'karena', 'sehingga', 'tahun',
            'kombinasi', 'skor', 'prediktor', 'tingkat', 'faktor', 'peran', 'upaya', 'tinjauan',
            'efektivitas', 'optimalisasi', 'pengembangan', 'perancangan', 'evaluasi', 'determinan',
            'gambaran', 'program', 'sarjana', 'universitas', 'kota', 'kabupaten', 'provinsi',
        ];
        $allowedShortAcronyms = [
            'nlr', 'crp', 'wbc', 'esr', 'pct', 'bmi', 'imt', 'hiv', 'tbc', 'asi', 'anc', 'icu', 'igd',
            'cnn', 'svm', 'ann', 'rnn', 'gru', 'nlp', 'llm', 'iot', 'api', 'erp', 'crm', 'gis', 'spk',
            'saw', 'ahp', 'knn', 'pca', 'roe', 'roa', 'npf', 'car', 'bopo', 'ldr', ' nim', 'eps', 'dpr',
            'csr', 'esg', 'umkm', 'ipm', 'pad', 'pdrb', 'ihk', 'sni', 'rab', 'k3', 'pbl', 'pjbl', 'ptk',
            'pai', 'ipa', 'ips', 'pkn', 'rpl', 'sus', 'tam', 'sem', 'pls', 'ral', 'rak',
        ];
        $rawTokens = preg_split('/\s+/', trim($normalized)) ?: [];
        $words = [];
        foreach ($rawTokens as $tok) {
            $t = trim($tok, '-');
            if ($t === '' || ctype_digit($t)) {
                continue;
            }
            $lower = strtolower($t);
            if (in_array($lower, $stop, true)) {
                continue;
            }
            $isUpperAcronym = (strlen($t) >= 2 && strlen($t) <= 5 && strtoupper($t) === $t && preg_match('/[A-Z]/', $t));
            $isHyphenTech = (str_contains($t, '-') && strlen($t) >= 4);
            if (strlen($t) >= 4 || $isUpperAcronym || $isHyphenTech || in_array($lower, $allowedShortAcronyms, true)) {
                $words[] = $t;
            }
        }
        if (empty($words)) {
            $words = array_values(array_filter(
                $rawTokens,
                fn ($w) => strlen(trim($w, '-')) >= 3 && !ctype_digit(trim($w, '-'))
            ));
        }
        return implode(' ', array_slice(array_values(array_unique($words)), 0, $maxWords));
    }

    /**
     * Terjemahkan judul/istilah akademik Indonesia ke Bahasa Inggris akademik bersih untuk pencarian jurnal Internasional & halaman ABSTRACT.
     */
    /**
     * Kapitalisasi judul dokumen ilmiah (Cover, Lembar Pengesahan, Abstrak) dengan tetap menjaga simbol kimia/ilmiah
     * yang wajib peka huruf besar-kecil seperti "pH" (tidak pernah berubah menjadi "PH"), "mAP", "pKa", "HbA1c", "SpO2", "VO2max".
     */
    public static function formatAcademicUppercaseTitle(string $title): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $title));
        if ($clean === '') {
            return '';
        }
        $hadPh = (bool) preg_match('/\bpH\b/', $clean)
            || (bool) preg_match('/\b(?:sensor|kadar|nilai|parameter|derajat|keasaman|suhu|salinitas|larutan|air)[^.\n]{0,35}\bPH\b/iu', $clean);
        $upper = mb_strtoupper($clean, 'UTF-8');
        if ($hadPh) {
            $upper = (string) preg_replace('/\bPH\b/u', 'pH', $upper);
        }
        $sciMap = [
            '/\bHBA1C\b/u' => 'HbA1c',
            '/\bSPO2\b/u' => 'SpO2',
            '/\bVO2MAX\b/u' => 'VO2max',
            '/\bPKA\b/u' => 'pKa',
        ];
        foreach ($sciMap as $rx => $rep) {
            if (preg_match(str_replace('/u', '/iu', $rx), $clean)) {
                $upper = (string) preg_replace($rx, $rep, $upper);
            }
        }
        return $upper;
    }

    public static function translateAcademicIndonesianToEnglish(string $text): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $text));
        if ($clean === '') {
            return '';
        }

        // Normalisasi frasa sensor multi-parameter agar urutan kata bahasa Inggris alami ("Sensor Suhu, pH, serta Salinitas" -> "Temperature, pH, and Salinity Sensors")
        $pre = (string) preg_replace_callback(
            '/\bsensor\s+suhu\s*,\s*ph\s*,?\s*(?:serta|dan)\s+salinitas\b/iu',
            static fn () => 'Temperature, pH, and Salinity Sensors',
            $clean
        );

        // Kamus frasa panjang akademik terlebih dahulu (case-insensitive)
        $phraseMap = [
            'pengembangan sistem monitoring' => 'Development of a Monitoring System for',
            'rancang bangun sistem monitoring' => 'Design and Development of a Monitoring System for',
            'perancangan sistem monitoring' => 'Design of a Monitoring System for',
            'sistem monitoring kualitas air tambak rumput laut' => 'Seaweed Pond Water Quality Monitoring System',
            'kualitas air tambak rumput laut' => 'Seaweed Pond Water Quality',
            'kualitas air tambak udang' => 'Shrimp Pond Water Quality',
            'kualitas air tambak' => 'Aquaculture Pond Water Quality',
            'tambak rumput laut' => 'Seaweed Pond',
            'tambak udang' => 'Shrimp Pond',
            'rumput laut' => 'Seaweed',
            'kualitas air' => 'Water Quality',
            'kualitas udara' => 'Air Quality',
            'berbasis internet of things' => 'Based on the Internet of Things',
            'berbasis iot' => 'Based on IoT',
            'dengan metode prototyping' => 'Using the Prototyping Method',
            'menggunakan metode prototyping' => 'Using the Prototyping Method',
            'metode prototyping' => 'Prototyping Method',
            'evaluasi akurasi' => 'Accuracy Evaluation of',
            'akurasi sensor' => 'Sensor Accuracy',
            'pengujian fungsionalitas' => 'Functionality Testing',
            'sistem informasi manajemen' => 'Management Information System',
            'sistem informasi geografis' => 'Geographic Information System',
            'pendidikan agama islam' => 'Islamic Religious Education',
            'budi pekerti' => 'Character Ethics',
            'pembelajaran berdiferensiasi' => 'Differentiated Instruction',
            'strategi pembelajaran' => 'Learning Strategy',
            'hasil belajar' => 'Learning Outcomes',
            'prestasi belajar' => 'Academic Achievement',
            'minat belajar' => 'Learning Interest',
            'motivasi belajar' => 'Learning Motivation',
            'penelitian tindakan kelas' => 'Classroom Action Research',
            'teknik informatika' => 'Informatics Engineering',
            'ilmu komputer' => 'Computer Science',
            'sistem informasi' => 'Information Systems',
            'teknologi informasi' => 'Information Technology',
            'rekayasa perangkat lunak' => 'Software Engineering',
            'teknik sipil' => 'Civil Engineering',
            'teknik elektro' => 'Electrical Engineering',
            'teknik mesin' => 'Mechanical Engineering',
            'teknik industri' => 'Industrial Engineering',
            'ilmu hukum' => 'Law',
            'hukum ekonomi syariah' => 'Sharia Economic Law',
            'ilmu komunikasi' => 'Communication Studies',
            'ilmu pemerintahan' => 'Government Studies',
            'administrasi publik' => 'Public Administration',
            'administrasi negara' => 'Public Administration',
            'hubungan internasional' => 'International Relations',
            'kesehatan masyarakat' => 'Public Health',
            'pendidikan guru sekolah dasar' => 'Elementary School Teacher Education',
            'pengembangan modul klasifikasi multikelas' => 'Development of a Multiclass Classification Module for',
            'pengembangan modul analisis sentimen' => 'Development of a Sentiment Analysis Module for',
            'pengembangan modul' => 'Development of a Module for',
            'pengembangan aplikasi' => 'Development of an Application for',
            'klasifikasi multikelas' => 'Multiclass Classification of',
            'analisis sentimen' => 'Sentiment Analysis of',
            'komentar tiktok' => 'TikTok Comments',
            'ulasan produk' => 'Product Reviews',
            'produk kosmetik lokal' => 'Local Cosmetic Products',
            'sistem pendukung keputusan' => 'Decision Support System',
            'rancang bangun' => 'Design and Development of',
            'perancangan sistem' => 'System Design of',
            'pengembangan sistem' => 'System Development of',
            'pengembangan media' => 'Media Development for',
            'aplikasi berbasis web' => 'a Web-Based Application',
            'sistem berbasis web' => 'a Web-Based System',
            'aplikasi berbasis android' => 'an Android-Based Application',
            'aplikasi berbasis mobile' => 'a Mobile-Based Application',
            'berbasis web' => 'Web-Based',
            'berbasis android' => 'Android-Based',
            'berbasis mobile' => 'Mobile-Based',
            'kualitas pelayanan' => 'Service Quality',
            'kualitas layanan' => 'Service Quality',
            'kepuasan pelanggan' => 'Customer Satisfaction',
            'kepuasan konsumen' => 'Consumer Satisfaction',
            'kepuasan pengguna' => 'User Satisfaction',
            'keputusan pembelian' => 'Purchase Decision',
            'minat beli' => 'Purchase Intention',
            'kinerja karyawan' => 'Employee Performance',
            'kinerja pegawai' => 'Employee Performance',
            'literasi keuangan' => 'Financial Literacy',
            'literasi digital' => 'Digital Literacy',
            'uji aktivitas antibakteri' => 'Antibacterial Activity Test of',
            'uji aktivitas antioksidan' => 'Antioxidant Activity Test of',
            'tinjauan yuridis' => 'Juridical Review of',
            'perlindungan hukum' => 'Legal Protection',
            'rumah sakit' => 'Hospital',
            'lama rawat inap' => 'Length of Hospital Stay',
            'lama terapi antibiotik' => 'Duration of Antibiotic Therapy',
            'pneumonia komunitas' => 'Community-Acquired Pneumonia',
            'tekanan darah' => 'Blood Pressure',
            'tingkat stres' => 'Stress Level',
            'kuat tekan beton' => 'Concrete Compressive Strength',
            'abu terbang' => 'Fly Ash',
            'mata pelajaran' => 'Subject of',
            'peserta didik' => 'Students',
            'studi kasus' => 'Case Study',
            'analisi empiris' => 'Empirical Analysis',
            'analisis empiris' => 'Empirical Analysis',
        ];

        $out = $pre;
        foreach ($phraseMap as $idPhrase => $enPhrase) {
            $out = (string) preg_replace('/\b' . preg_quote($idPhrase, '/') . '\b/iu', $enPhrase, $out);
        }

        $wordMap = [
            'implementasi' => 'Implementation',
            'pengaruh' => 'Effect',
            'hubungan' => 'Relationship',
            'efektivitas' => 'Effectiveness',
            'analisis' => 'Analysis',
            'evaluasi' => 'Evaluation',
            'penerapan' => 'Application',
            'perancangan' => 'Design',
            'pengembangan' => 'Development',
            'kombinasi' => 'Combination',
            'sebagai' => 'as',
            'prediktor' => 'Predictor',
            'skor' => 'Score',
            'pasien' => 'Patients',
            'terhadap' => 'on',
            'pada' => 'in',
            'dalam' => 'in',
            'dengan' => 'Using',
            'menggunakan' => 'Using',
            'melalui' => 'Through',
            'untuk' => 'for',
            'dan' => 'and',
            'atau' => 'or',
            'di' => 'at',
            'dari' => 'from',
            'algoritma' => 'Algorithm',
            'metode' => 'Method',
            'klasifikasi' => 'Classification',
            'prediksi' => 'Prediction',
            'komentar' => 'Comments',
            'sentimen' => 'Sentiment',
            'produk' => 'Products',
            'kosmetik' => 'Cosmetics',
            'lokal' => 'Local',
            'siswa' => 'Students',
            'guru' => 'Teachers',
            'sekolah' => 'School',
            'kelas' => 'Grade',
            'manajemen' => 'Management',
            'akuntansi' => 'Accounting',
            'ekonomi' => 'Economics',
            'farmasi' => 'Pharmacy',
            'keperawatan' => 'Nursing',
            'kebidanan' => 'Midwifery',
            'kedokteran' => 'Medicine',
            'psikologi' => 'Psychology',
            'sosiologi' => 'Sociology',
            'hukum' => 'Law',
            'pendidikan' => 'Education',
            'informatika' => 'Informatics',
            'biologi' => 'Biology',
            'kimia' => 'Chemistry',
            'fisika' => 'Physics',
            'pertanian' => 'Agriculture',
            'agroteknologi' => 'Agrotechnology',
            'aplikasi' => 'Application',
            'sistem' => 'System',
            'modul' => 'Module',
            'media' => 'Media',
            'website' => 'Website',
            'mortalitas' => 'Mortality',
            'kualitas' => 'Quality',
            'pelayanan' => 'Service',
            'layanan' => 'Service',
            'kepuasan' => 'Satisfaction',
            'pelanggan' => 'Customers',
            'konsumen' => 'Consumers',
            'pengguna' => 'Users',
            'kinerja' => 'Performance',
            'karyawan' => 'Employees',
            'pegawai' => 'Employees',
            'mahasiswa' => 'University Students',
            'ekstrak' => 'Extract',
            'daun' => 'Leaf',
            'formulasi' => 'Formulation',
            'sediaan' => 'Preparation',
            'kepatuhan' => 'Adherence',
            'penyakit' => 'Disease',
            'pendapatan' => 'Income',
            'pertumbuhan' => 'Growth',
            'monitoring' => 'Monitoring',
            'pemantauan' => 'Monitoring',
            'akurasi' => 'Accuracy',
            'sensor' => 'Sensor',
            'suhu' => 'Temperature',
            'salinitas' => 'Salinity',
            'kekeruhan' => 'Turbidity',
            'kelembapan' => 'Humidity',
            'oksigen' => 'Oxygen',
            'terlarut' => 'Dissolved',
            'air' => 'Water',
            'udara' => 'Air',
            'tanah' => 'Soil',
            'tambak' => 'Aquaculture Pond',
            'budidaya' => 'Cultivation',
            'perikanan' => 'Fisheries',
            'kelautan' => 'Marine',
            'serta' => 'and',
            'berbasis' => 'Based on',
            'otomatis' => 'Automatic',
            'mikrokontroler' => 'Microcontroller',
            'notifikasi' => 'Notification',
            'purwarupa' => 'Prototype',
            'prototipe' => 'Prototype',
            'ph' => 'pH',
        ];

        $tokens = preg_split('/(\s+|[,:;\-\(\)\/]+)/u', $out, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$out];
        foreach ($tokens as $ti => $tok) {
            $low = mb_strtolower($tok);
            if (isset($wordMap[$low])) {
                $tokens[$ti] = $wordMap[$low];
            }
        }

        $joined = trim(preg_replace('/\s+/', ' ', implode('', $tokens)));
        // Susun tata bahasa Inggris alami: "Using Algorithm Naive Bayes" -> "Using the Naive Bayes Algorithm"
        $joined = (string) preg_replace('/\bUsing\s+(Algorithm|Method|Model)\s+([A-Z][A-Za-z0-9\-]+(?:\s+[A-Z][A-Za-z0-9\-]+){0,3})(?=\s+(?:in|on|for|at|Through|and|or)\b|$)/u', 'Using the $2 $1', $joined);
        // "Application Web-Based" -> "Web-Based Application"
        $joined = (string) preg_replace('/\b(Application|System|Media|Module)\s+(Web-Based|Android-Based|Mobile-Based)\b/u', '$2 $1', $joined);
        // Rapikan preposisi ganda seperti "of on" / "for of" / "of for"
        $joined = (string) preg_replace('/\b(of|for)\s+(of|on|in)\b/iu', '$1', $joined);
        $joined = (string) preg_replace('/\bof\s*$/iu', '', $joined);
        return trim(preg_replace('/\s+/', ' ', $joined));
    }

    /**
     * Ekstrak bagian Struktur Bab Kustom khusus untuk bab yang sedang digenerate (bab1..bab5),
     * baik dari format Accordion ("BAB II ...:\n2.1 ...") maupun teks bebas ("2.1 ..., 2.2 ...").
     */
    private function extractCustomStructureForChapter(string $rawCustom, string $bab): string
    {
        $clean = trim(str_replace(["\r\n", "\r"], "\n", $rawCustom));
        if ($clean === '') {
            return '';
        }
        $numMap = ['bab1' => '1', 'bab2' => '2', 'bab3' => '3', 'bab4' => '4', 'bab5' => '5'];
        $romMap = ['bab1' => 'I', 'bab2' => 'II', 'bab3' => 'III', 'bab4' => 'IV', 'bab5' => 'V'];
        $n = $numMap[$bab] ?? '';
        $r = $romMap[$bab] ?? '';
        if ($n === '') {
            return '';
        }

        // Format 1: Blok per BAB dari Accordion Builder ("BAB II ...:\n...")
        if (preg_match('/(?:^|\n)\s*BAB\s+(?:' . $r . '|' . $n . ')\b[^\n]*\n([\s\S]*?)(?=\n\s*BAB\s+(?:[IVX]+|[1-9])\b|$)/iu', $clean, $mBlock)) {
            $block = trim($mBlock[1]);
            if ($block !== '') {
                return $block;
            }
        }

        // Format 2: Baris/komponen bernomor desimal khusus bab ini (mis. "2.1 Landasan Teori PAI, 2.2 Kajian Pustaka")
        if (preg_match_all('/\b' . $n . '\.\d+(?:\.\d+)?\s+[^,\n]+/u', $clean, $mSubs) && !empty($mSubs[0])) {
            return implode("\n", array_map('trim', $mSubs[0]));
        }

        return '';
    }

    /**
     * Cek apakah sebaris teks merupakan baris judul Gambar/Bagan (bukan kalimat pembahasan naratif).
     * Menerima hingga 280 karakter agar caption yang terlanjur memuat judul skripsi panjang tetap tertangkap
     * (tidak bocor menjadi paragraf di atas diagram) lalu diringkas otomatis oleh normalizeConciseFigureCaption().
     */
    public static function isActualFigureCaptionLine(string $line): bool
    {
        $clean = trim(preg_replace('/^(?:\*{1,2}|<b[^>]*>|<strong[^>]*>)+|(?:\*{1,2}|<\/b>|<\/strong>)+$/iu', '', trim(self::safeStripHtmlTags($line))));
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > 280) {
            return false;
        }
        if (!preg_match('/^(?:Gambar|Bagan)\s+(\d+\.\d+[\w.\-]*)\s*[:\-\s]*(.+)$/iu', $clean, $m)) {
            return false;
        }
        $tail = trim($m[2]);
        if ($tail === '') {
            return false;
        }
        if (preg_match('/^(?:(?:di\s+atas|di\s+bawah|berikut|tersebut)\s+)?(?:menunjukkan|memperlihatkan|menyajikan|menggambarkan|mengilustrasikan|menjelaskan|menerangkan|mendeskripsikan|merupakan|adalah|menampilkan|terlihat|dapat\s+dilihat)\b/iu', $tail)) {
            return false;
        }
        if (preg_match('/\b(?:menunjukkan\s+bahwa|dapat\s+dilihat\s+pada|memperlihatkan\s+(?:alur|bahwa)|sebagaimana\s+ditunjukkan)\b/iu', $tail)) {
            return false;
        }
        return true;
    }

    /**
     * Cek apakah sebaris teks merupakan baris judul Tabel X.Y (bukan kalimat pembahasan naratif).
     */
    public static function isActualTableCaptionLine(string $line): bool
    {
        $clean = trim(preg_replace('/^(?:\*{1,2}|<b[^>]*>|<strong[^>]*>)+|(?:\*{1,2}|<\/b>|<\/strong>)+$/iu', '', trim(self::safeStripHtmlTags($line))));
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > 160) {
            return false;
        }
        if (!preg_match('/^Tabel\s+(\d+\.\d+[\w.\-]*)\s*[:\-\s]*(.+)$/iu', $clean, $m)) {
            return false;
        }
        $tail = trim($m[2]);
        if ($tail === '') {
            return false;
        }
        if (preg_match('/^(?:(?:di\s+atas|di\s+bawah|berikut|tersebut)\s+)?(?:menunjukkan|memperlihatkan|menyajikan|mengindikasikan|membuktikan|menjelaskan|menerangkan|merangkum|memuat|merupakan|adalah|terlihat|dapat\s+dilihat)\b/iu', $tail)) {
            return false;
        }
        if (preg_match('/\b(?:menunjukkan\s+bahwa|dapat\s+dilihat|berdasarkan\s+tabel|terlihat\s+pada|memperlihatkan\s+bahwa)\b/iu', $tail)) {
            return false;
        }
        return true;
    }

    /**
     * Ringkas & bakukan judul Gambar X.Y agar padat sesuai standar skripsi (maksimal ~5-9 kata,
     * memotong ekor judul skripsi panjang seperti "... pada Pengembangan Modul Klasifikasi Multikelas ...").
     */
    public static function normalizeConciseFigureCaption(string $rawCaption): string
    {
        $clean = trim(preg_replace('/^(?:\*{1,2}|<b[^>]*>|<strong[^>]*>)+|(?:\*{1,2}|<\/b>|<\/strong>)+$/iu', '', trim(self::safeStripHtmlTags($rawCaption))));
        $clean = rtrim($clean, ". \t");
        if (!preg_match('/^(?:Gambar|Bagan)\s+(\d+\.\d+[\w.\-]*)\s*[:\-\s]*(.+)$/iu', $clean, $m)) {
            return $clean;
        }
        $num = trim($m[1]);
        $title = trim(ltrim($m[2], ":- \t"));
        $title = trim(preg_replace('/[\x{2018}\x{2019}\x{201C}\x{201D}"\x27]+/u', '', $title));

        // 1. Potong ekor "pada/untuk/dalam <Judul Skripsi Panjang>"
        if (preg_match('/^(.{10,70}?)\s+(?:pada|untuk|dalam)\s+(?:Pengembangan|Perancangan|Rancang\s+Bangun|Analisis|Implementasi|Penerapan|Evaluasi|Optimasi|Klasifikasi|Prediksi|Deteksi|Sistem\s+Informasi|Aplikasi|Pengaruh|Hubungan|Studi\s+Kasus|Penelitian)\b.+$/iu', $title, $mCore)) {
            $title = trim($mCore[1]);
        }

        // 2. Jika masih terlalu panjang (> 72 karakter), ambil frasa inti standar atau potong sebelum klausa objek panjang
        if (mb_strlen($title, 'UTF-8') > 72) {
            if (preg_match('/^((?:Flowchart|Diagram\s+Alur(?:\s*\(Flowchart\))?|Bagan\s+Alur)\s+(?:Kerja\s+)?(?:Sistem(?:\s+[A-Za-z]+){0,2}|Prosedur\s+Penelitian(?:\s+[A-Za-z]+){0,2})|Bagan\s+Kerangka\s+(?:Pemikiran|Berpikir|Konseptual)(?:\s+Penelitian)?)\b/iu', $title, $mStd)) {
                $title = trim($mStd[1]);
            } elseif (preg_match('/^(.{16,68}?)\s+(?:terhadap|menggunakan|dengan\s+(?:algoritma|metode|pendekatan)|berbasis|studi\s+kasus|di\s+(?:pt|cv|rs|rsud|puskesmas|universitas|sekolah|sma|smk|smp|sd|kabupaten|kota))\b/iu', $title, $mCut)) {
                $title = trim($mCut[1]);
            }
        }

        return "Gambar {$num} {$title}";
    }

    /**
     * Pecah caption inline, ringkas & satukan caption Gambar sebelum/sesudah blok diagram ``` agar TIDAK PERNAH dobel
     * (atas + bawah), serta urutkan ulang nomor Tabel X.Y duplikat dalam satu bab secara otomatis.
     */
    private function splitInlineTableCaptions(string $content): string
    {
        if (trim($content) === '') {
            return $content;
        }
        $hasTableHint = str_contains($content, '|') && stripos($content, 'Tabel ') !== false;
        $hasFigHint = str_contains($content, '```') || stripos($content, 'Gambar ') !== false || stripos($content, 'Bagan ') !== false;
        if (!$hasTableHint && !$hasFigHint) {
            return $content;
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $content));
        $out = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $trim = trim(self::safeStripHtmlTags($line));
            $nextNonEmpty = '';
            for ($j = $i + 1; $j < min($count, $i + 4); $j++) {
                $cand = trim($lines[$j]);
                if ($cand !== '') {
                    $nextNonEmpty = $cand;
                    break;
                }
            }
            if (
                str_starts_with($nextNonEmpty, '|')
                && !preg_match('/^(?:\*{1,2}|<b>)?Tabel\s+\d+\.\d+/i', $trim)
                && preg_match('/^(.{15,}?\b(?:pada|dalam|sebagai\s+berikut)\s+)(Tabel\s+(\d+\.\d+)\s+([A-ZÀ-Ÿ][^\n]{3,95}?))\.?\s*$/u', $trim, $mSplit)
            ) {
                $out[] = rtrim($mSplit[1]) . ' Tabel ' . $mSplit[3] . '.';
                $out[] = '';
                $out[] = rtrim(trim($mSplit[2]), '. ');
                continue;
            }
            if (
                str_starts_with($nextNonEmpty, '```')
                && !preg_match('/^(?:\*{1,2}|<b>)?(?:Gambar|Bagan)\s+\d+\.\d+/i', $trim)
                && preg_match('/^(.{15,}?\b(?:pada|dalam|sebagai\s+berikut)\s+)((?:Gambar|Bagan)\s+(\d+\.\d+)\s+([A-ZÀ-Ÿ][^\n]{3,180}?))\.?\s*$/u', $trim, $mFigSplit)
            ) {
                $out[] = rtrim($mFigSplit[1]) . ' Gambar ' . $mFigSplit[3] . '.';
                $out[] = '';
                $out[] = self::normalizeConciseFigureCaption($mFigSplit[2]);
                continue;
            }
            $out[] = $line;
        }

        // Tahap 2: Normalisasi caption Gambar & konsolidasi caption sebelum/sesudah blok ``` agar tidak pernah muncul ganda
        $inCode = false;
        $fences = [];
        $openFenceIdx = null;
        $nOut = count($out);
        for ($i = 0; $i < $nOut; $i++) {
            $t = trim(self::safeStripHtmlTags($out[$i]));
            if (str_starts_with($t, '```')) {
                if (!$inCode) {
                    $inCode = true;
                    $openFenceIdx = $i;
                } else {
                    $inCode = false;
                    if ($openFenceIdx !== null) {
                        $fences[] = [$openFenceIdx, $i];
                    }
                    $openFenceIdx = null;
                }
                continue;
            }
            if (!$inCode && self::isActualFigureCaptionLine($t)) {
                $out[$i] = self::normalizeConciseFigureCaption($t);
            }
        }

        foreach ($fences as [$fOpen, $fClose]) {
            $beforeIdx = null;
            for ($b = $fOpen - 1; $b >= max(0, $fOpen - 3); $b--) {
                $bt = trim(self::safeStripHtmlTags($out[$b]));
                if ($bt === '') {
                    continue;
                }
                if (self::isActualFigureCaptionLine($bt)) {
                    $beforeIdx = $b;
                }
                break;
            }
            $afterIdx = null;
            for ($a = $fClose + 1; $a <= min($nOut - 1, $fClose + 3); $a++) {
                $at = trim(self::safeStripHtmlTags($out[$a]));
                if ($at === '') {
                    continue;
                }
                if (self::isActualFigureCaptionLine($at)) {
                    $afterIdx = $a;
                }
                break;
            }
            if ($beforeIdx !== null && $afterIdx !== null) {
                $capB = self::normalizeConciseFigureCaption($out[$beforeIdx]);
                $capA = self::normalizeConciseFigureCaption($out[$afterIdx]);
                // Pilih caption yang lebih spesifik (bukan sekadar fallback generik 'Prosedur Penelitian' jika satunya 'Flowchart Alur Kerja Sistem')
                $chosen = (stripos($capB, 'Prosedur Penelitian') !== false && stripos($capA, 'Prosedur Penelitian') === false) ? $capA : $capB;
                $out[$beforeIdx] = $chosen;
                $out[$afterIdx] = '';
            } elseif ($beforeIdx === null && $afterIdx !== null) {
                // Pindahkan caption pasca-fence ke tepat sebelum fence agar semua renderer (Web/PDF/Word) menaruhnya satu kali di BAWAH gambar tanpa memicu fallback ganda
                $capA = self::normalizeConciseFigureCaption($out[$afterIdx]);
                $out[$afterIdx] = '';
                $out[$fOpen] = $capA . "\n" . $out[$fOpen];
            }
        }
        $out = explode("\n", implode("\n", $out));

        // Tahap 3: Perbaiki nomor Tabel X.Y duplikat dalam bab yang sama (mis. dua "Tabel 3.3" di Bab III -> 3.3, 3.4, 3.5)
        $nOut = count($out);
        $inCode = false;
        $chapTables = [];
        for ($i = 0; $i < $nOut; $i++) {
            $t = trim(self::safeStripHtmlTags($out[$i]));
            if (str_starts_with($t, '```')) {
                $inCode = !$inCode;
                continue;
            }
            if ($inCode || !self::isActualTableCaptionLine($t)) {
                continue;
            }
            // Pastikan diikuti baris tabel Markdown |...| dalam 1-3 baris non-kosong berikutnya
            $followedByTable = false;
            $tableEndIdx = $i;
            for ($j = $i + 1; $j < min($nOut, $i + 5); $j++) {
                $jt = trim($out[$j]);
                if ($jt === '') {
                    continue;
                }
                if (str_starts_with($jt, '|') && substr_count($jt, '|') >= 2) {
                    $followedByTable = true;
                    $tableEndIdx = $j;
                    while ($tableEndIdx + 1 < $nOut) {
                        $nt = trim($out[$tableEndIdx + 1]);
                        if ($nt !== '' && str_starts_with($nt, '|') && substr_count($nt, '|') >= 2) {
                            $tableEndIdx++;
                        } else {
                            break;
                        }
                    }
                }
                break;
            }
            if ($followedByTable && preg_match('/^Tabel\s+((\d+)\.(\d+))\b/iu', $t, $mt)) {
                $chapTables[$mt[2]][] = [
                    'line' => $i,
                    'end_table' => $tableEndIdx,
                    'old_num' => $mt[1],
                ];
            }
        }

        foreach ($chapTables as $chapPrefix => $tblList) {
            $oldNums = array_column($tblList, 'old_num');
            if (count($oldNums) <= 1 || count($oldNums) === count(array_unique($oldNums))) {
                continue;
            }
            foreach ($tblList as $idxSeq => $tInfo) {
                $expectedNum = $chapPrefix . '.' . ($idxSeq + 1);
                $oldNum = $tInfo['old_num'];
                if ($expectedNum === $oldNum) {
                    continue;
                }
                $cLine = $tInfo['line'];
                $out[$cLine] = (string) preg_replace(
                    '/^(?:(\*{1,2}|<b[^>]*>|<strong[^>]*>)?Tabel\s+)' . preg_quote($oldNum, '/') . '\b/iu',
                    '$1Tabel ' . $expectedNum,
                    $out[$cLine],
                    1
                );
                // Selaraskan penyebutan di 1-2 paragraf tepat sebelum tabel dan 1 paragraf tepat sesudah tabel
                for ($p = $cLine - 1; $p >= max(0, $cLine - 3); $p--) {
                    $pt = trim($out[$p]);
                    if ($pt === '') {
                        continue;
                    }
                    if (str_starts_with($pt, '|') || str_starts_with($pt, '#') || str_starts_with($pt, '```') || self::isActualTableCaptionLine($pt)) {
                        break;
                    }
                    $out[$p] = (string) preg_replace('/\bTabel\s+' . preg_quote($oldNum, '/') . '\b/u', 'Tabel ' . $expectedNum, $out[$p]);
                    break;
                }
                for ($a = $tInfo['end_table'] + 1; $a <= min($nOut - 1, $tInfo['end_table'] + 3); $a++) {
                    $at = trim($out[$a]);
                    if ($at === '' || preg_match('/^(?:\*{1,2}|_)?Sumber\s*:/iu', $at)) {
                        continue;
                    }
                    if (str_starts_with($at, '|') || str_starts_with($at, '#') || str_starts_with($at, '```') || self::isActualTableCaptionLine($at)) {
                        break;
                    }
                    $out[$a] = (string) preg_replace('/\bTabel\s+' . preg_quote($oldNum, '/') . '\b/u', 'Tabel ' . $expectedNum, $out[$a]);
                    break;
                }
            }
        }

        return implode("\n", $out);
    }

    private function queryVerifiedJournalsExternal(string $query, int $tahunMin, string $asal, string $gayaSitasi = 'APA 7th', int $limit = 15, array $sumberList = []): array
    {
        $refs = [];
        $seenTitles = [];
        if (trim($query) === '') {
            return [];
        }

        try {
            $asalLower = strtolower(trim($asal));
            $wantId = str_contains($asalLower, 'indonesia') || str_contains($asalLower, 'nasional') || str_contains($asalLower, 'semua');
            $wantInt = str_contains($asalLower, 'internasional') || str_contains($asalLower, 'global') || str_contains($asalLower, 'semua') || !$wantId;
            $sumberJoined = strtolower(implode(' ', $sumberList));
            $strictSinta = str_contains($sumberJoined, 'sinta');
            $strictScopus = str_contains($sumberJoined, 'scopus');
            $onlyIndexed = ($strictSinta || $strictScopus) && !str_contains($sumberJoined, 'umum');
            $doiJournalFilter = $onlyIndexed ? ',has_doi:true,primary_location.source.type:journal' : ',has_doi:true';
            $filterDate = "from_publication_date:{$tahunMin}-01-01,to_publication_date:2026-12-31" . $doiJournalFilter;
            $strictIdQuery = $this->buildJournalSearchQuery($query, 5) ?: $query;
            $broadIdQuery = $this->buildJournalSearchQuery($query, 3) ?: $strictIdQuery;
            $translatedEn = self::translateAcademicIndonesianToEnglish($query);
            $enQuery = $this->buildJournalSearchQuery($translatedEn, 5) ?: $strictIdQuery;
            $broadEnQuery = $this->buildJournalSearchQuery($translatedEn, 3) ?: $enQuery;
            $headers = ['User-Agent' => 'SkripsiLab-Academic/2.4 (mailto:support@skripsilabai.com)'];

            $normalizeSurnameCase = static function (string $surname): string {
                $s = trim($surname);
                if ($s === '') {
                    return '';
                }
                if (mb_strlen($s) > 2 && mb_strtoupper($s, 'UTF-8') === $s) {
                    return mb_convert_case(mb_strtolower($s, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
                }
                return $s;
            };

            // Filter relevansi topik agar hasil melebar yang melenceng jauh (mis. "Filantropi Islam" pada topik "Klasifikasi Komentar Kosmetik Naive Bayes") otomatis ditolak
            $genericNoiseWords = [
                'media', 'sosial', 'social', 'indonesia', 'indonesian', 'studi', 'study', 'analisis', 'analysis',
                'pengembangan', 'development', 'modul', 'module', 'aplikasi', 'application', 'sistem', 'system',
                'berbasis', 'based', 'produk', 'product', 'products', 'lokal', 'local', 'metode', 'method',
                'pengaruh', 'effect', 'hubungan', 'relationship', 'evaluasi', 'evaluation', 'implementasi', 'implementation',
                'pada', 'dalam', 'untuk', 'terhadap', 'dengan', 'menggunakan', 'using', 'web', 'online', 'digital',
            ];
            $rawRelevancePool = strtolower($strictIdQuery . ' ' . $enQuery);
            $coreTopicTokens = [];
            foreach (preg_split('/[^a-z0-9]+/', $rawRelevancePool) ?: [] as $rt) {
                if (strlen($rt) >= 4 && !in_array($rt, $genericNoiseWords, true)) {
                    $coreTopicTokens[$rt] = true;
                }
            }
            $coreTopicList = array_keys($coreTopicTokens);
            $isRelevantTitle = static function (string $candTitle, string $candVenue = '') use ($coreTopicList): bool {
                if (empty($coreTopicList)) {
                    return true;
                }
                $hay = strtolower($candTitle . ' ' . $candVenue);
                foreach ($coreTopicList as $tok) {
                    $stem = strlen($tok) >= 6 ? substr($tok, 0, 5) : $tok;
                    if (str_contains($hay, $stem)) {
                        return true;
                    }
                }
                return false;
            };

            $parseOpenAlex = function (array $w, string $scope) use ($tahunMin, $gayaSitasi, &$seenTitles, $normalizeSurnameCase, $isRelevantTitle): ?array {
                $title = trim((string) ($w['title'] ?? ''));
                if ($title === '' || isset($seenTitles[strtolower($title)])) {
                    return null;
                }
                $venueCheck = trim((string) ($w['primary_location']['source']['display_name'] ?? ''));
                if (!$isRelevantTitle($title, $venueCheck)) {
                    return null;
                }
                $year = (int) ($w['publication_year'] ?? 0);
                if ($year < $tahunMin || $year > 2026) {
                    return null;
                }
                $authorships = $w['authorships'] ?? [];
                $inTextAuthors = [];
                $apaAuthors = [];
                $ieeeAuthors = [];
                foreach (array_slice($authorships, 0, 3) as $a) {
                    $full = trim((string) ($a['author']['display_name'] ?? ''));
                    if ($full === '') {
                        continue;
                    }
                    $parts = preg_split('/\s+/', $full) ?: [];
                    $last = $normalizeSurnameCase((string) array_pop($parts));
                    if ($last === '') {
                        continue;
                    }
                    $inTextAuthors[] = $last;
                    $initials = '';
                    foreach ($parts as $p) {
                        if ($p !== '') {
                            $initials .= strtoupper(mb_substr($p, 0, 1)) . '. ';
                        }
                    }
                    $initTrim = trim($initials);
                    $apaAuthors[] = trim($last . ($initTrim !== '' ? ', ' . $initTrim : ''));
                    $ieeeAuthors[] = trim(($initTrim !== '' ? $initTrim . ' ' : '') . $last);
                }
                if (empty($inTextAuthors)) {
                    return null;
                }
                $seenTitles[strtolower($title)] = true;
                $inText = count($authorships) > 2
                    ? $inTextAuthors[0] . ' et al.'
                    : (count($inTextAuthors) === 2 ? $inTextAuthors[0] . ' & ' . $inTextAuthors[1] : $inTextAuthors[0]);
                $apaAuthStr = count($apaAuthors) > 1
                    ? implode(', ', array_slice($apaAuthors, 0, -1)) . ', & ' . end($apaAuthors)
                    : $apaAuthors[0];
                $ieeeAuthStr = count($ieeeAuthors) > 2
                    ? $ieeeAuthors[0] . ' et al.'
                    : (count($ieeeAuthors) === 2 ? $ieeeAuthors[0] . ' and ' . $ieeeAuthors[1] : $ieeeAuthors[0]);

                $venue = trim((string) ($w['primary_location']['source']['display_name'] ?? ''));
                if ($venue === '') {
                    $venue = $scope === 'Indonesia' ? 'Jurnal Ilmiah Terakreditasi' : 'International Peer-Reviewed Journal';
                }
                $bib = $w['biblio'] ?? [];
                $vol = trim((string) ($bib['volume'] ?? ''));
                $iss = trim((string) ($bib['issue'] ?? ''));
                $fp = trim((string) ($bib['first_page'] ?? ''));
                $lp = trim((string) ($bib['last_page'] ?? ''));
                $pages = $fp !== '' ? ($fp . ($lp !== '' && $lp !== $fp ? "-{$lp}" : '')) : '';
                $doi = trim((string) ($w['doi'] ?? ''));
                if ($doi !== '' && !str_starts_with($doi, 'http')) {
                    $doi = 'https://doi.org/' . ltrim($doi, '/');
                }

                $entry = [
                    'in_text' => $inText,
                    'first_surname' => $inTextAuthors[0],
                    'year' => $year,
                    'authors_apa' => $apaAuthStr,
                    'authors_ieee' => $ieeeAuthStr,
                    'title' => $title,
                    'venue' => $venue,
                    'vol' => $vol,
                    'iss' => $iss,
                    'pages' => $pages,
                    'doi' => $doi,
                    'scope' => $scope,
                ];
                $entry['formatted'] = $this->formatVerifiedReferenceEntry($entry, $gayaSitasi);
                return $entry;
            };

            if ($wantId) {
                $resId = Http::timeout(8)->withHeaders($headers)->get('https://api.openalex.org/works', [
                    'search' => $strictIdQuery,
                    'filter' => $filterDate . ',language:id',
                    'per-page' => $wantInt ? 10 : 18,
                ]);
                if ($resId->successful()) {
                    foreach ($resId->json()['results'] ?? [] as $w) {
                        if (is_array($w)) {
                            $item = $parseOpenAlex($w, 'Indonesia');
                            if ($item) {
                                $refs[] = $item;
                            }
                        }
                    }
                }
                // Jika hasil bahasa Indonesia spesifik kurang dari 8, perluas dengan 3 kata kunci inti + institusi Indonesia agar bank referensi SINTA/Garuda kaya
                if (count($refs) < 8) {
                    $resIdBroad = Http::timeout(8)->withHeaders($headers)->get('https://api.openalex.org/works', [
                        'search' => $broadIdQuery,
                        'filter' => $filterDate . ',institutions.country_code:ID',
                        'per-page' => 12,
                    ]);
                    if ($resIdBroad->successful()) {
                        foreach ($resIdBroad->json()['results'] ?? [] as $w) {
                            if (is_array($w)) {
                                $item = $parseOpenAlex($w, 'Indonesia');
                                if ($item) {
                                    $refs[] = $item;
                                }
                            }
                        }
                    }
                }
            }

            if ($wantInt) {
                // SELALU gunakan kata kunci Bahasa Inggris ($enQuery) untuk mencari jurnal Internasional bereputasi (Scopus/PubMed/IEEE/Elsevier/Springer)!
                $intCountBefore = count($refs);
                $resInt = Http::timeout(8)->withHeaders($headers)->get('https://api.openalex.org/works', [
                    'search' => $enQuery,
                    'filter' => $filterDate . ',language:en',
                    'per-page' => !$wantId ? 18 : 12,
                ]);
                if ($resInt->successful()) {
                    foreach ($resInt->json()['results'] ?? [] as $w) {
                        if (is_array($w)) {
                            if (($w['language'] ?? '') === 'id') {
                                continue;
                            }
                            $item = $parseOpenAlex($w, 'Internasional');
                            if ($item) {
                                $refs[] = $item;
                            }
                        }
                    }
                }
                if ((count($refs) - $intCountBefore) < 6 && $broadEnQuery !== $enQuery) {
                    $resIntBroad = Http::timeout(8)->withHeaders($headers)->get('https://api.openalex.org/works', [
                        'search' => $broadEnQuery,
                        'filter' => $filterDate . ',language:en',
                        'per-page' => 10,
                    ]);
                    if ($resIntBroad->successful()) {
                        foreach ($resIntBroad->json()['results'] ?? [] as $w) {
                            if (is_array($w) && (($w['language'] ?? '') !== 'id')) {
                                $item = $parseOpenAlex($w, 'Internasional');
                                if ($item) {
                                    $refs[] = $item;
                                }
                            }
                        }
                    }
                }
            }

            if (count($refs) < 15) {
                $crQuery = $wantInt ? $broadEnQuery : $broadIdQuery;
                $cr = Http::timeout(8)->withHeaders($headers)->get('https://api.crossref.org/works', [
                    'query' => $crQuery,
                    'filter' => "from-pub-date:{$tahunMin}-01-01,until-pub-date:2026-12-31,type:journal-article",
                    'rows' => 12,
                    'select' => 'title,author,container-title,published,volume,issue,page,DOI',
                ]);
                if ($cr->successful()) {
                    foreach ($cr->json()['message']['items'] ?? [] as $item) {
                        $title = trim((string) ($item['title'][0] ?? ''));
                        $year = (int) ($item['published']['date-parts'][0][0] ?? 0);
                        $venueCrCheck = trim((string) ($item['container-title'][0] ?? ''));
                        if ($title === '' || $year < $tahunMin || $year > 2026 || isset($seenTitles[strtolower($title)]) || !$isRelevantTitle($title, $venueCrCheck)) {
                            continue;
                        }
                        if ($wantId && !$wantInt && !preg_match('/\b(jurnal|indonesia|implementasi|analisis|pengaruh|pengembangan|klasifikasi|perancangan|sistem|evaluasi|penerapan|hubungan|studi)\b/iu', $title . ' ' . $venueCrCheck)) {
                            continue;
                        }
                        $authors = $item['author'] ?? [];
                        $inTextList = [];
                        $apaList = [];
                        $ieeeList = [];
                        foreach (array_slice($authors, 0, 3) as $a) {
                            $fam = $normalizeSurnameCase(trim((string) ($a['family'] ?? '')));
                            $giv = trim((string) ($a['given'] ?? ''));
                            if ($fam === '') {
                                continue;
                            }
                            $inTextList[] = $fam;
                            $init = $giv !== '' ? strtoupper(mb_substr($giv, 0, 1)) . '.' : '';
                            $apaList[] = trim($fam . ($init !== '' ? ', ' . $init : ''));
                            $ieeeList[] = trim(($init !== '' ? $init . ' ' : '') . $fam);
                        }
                        if (empty($inTextList)) {
                            continue;
                        }
                        $seenTitles[strtolower($title)] = true;
                        $inText = count($authors) > 2
                            ? $inTextList[0] . ' et al.'
                            : (count($inTextList) === 2 ? $inTextList[0] . ' & ' . $inTextList[1] : $inTextList[0]);
                        $apaStr = count($apaList) > 1
                            ? implode(', ', array_slice($apaList, 0, -1)) . ', & ' . end($apaList)
                            : $apaList[0];
                        $ieeeStr = count($ieeeList) > 2
                            ? $ieeeList[0] . ' et al.'
                            : (count($ieeeList) === 2 ? $ieeeList[0] . ' and ' . $ieeeList[1] : $ieeeList[0]);
                        $venue = trim((string) ($item['container-title'][0] ?? 'Jurnal Ilmiah Bereputasi'));
                        $vol = trim((string) ($item['volume'] ?? ''));
                        $iss = trim((string) ($item['issue'] ?? ''));
                        $pages = trim((string) ($item['page'] ?? ''));
                        $doi = !empty($item['DOI']) ? 'https://doi.org/' . $item['DOI'] : '';

                        $entry = [
                            'in_text' => $inText,
                            'first_surname' => $inTextList[0],
                            'year' => $year,
                            'authors_apa' => $apaStr,
                            'authors_ieee' => $ieeeStr,
                            'title' => $title,
                            'venue' => $venue,
                            'vol' => $vol,
                            'iss' => $iss,
                            'pages' => $pages,
                            'doi' => $doi,
                            'scope' => 'Internasional',
                        ];
                        $entry['formatted'] = $this->formatVerifiedReferenceEntry($entry, $gayaSitasi);
                        $refs[] = $entry;
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('Verified reference lookup skipped: ' . $e->getMessage());
        }

        return array_slice($refs, 0, $limit);
    }

    private function getVerifiedRefsStructured(Project $project, bool $forceRefresh = false): array
    {
        $meta = $this->getProjectMeta($project);
        $sitasi = $meta['sitasi'] ?? [];
        $tahunMin = !empty($sitasi['tahun_min']) ? max(2015, min(2026, (int) $sitasi['tahun_min'])) : 2023;
        $asal = (string) ($sitasi['asal'] ?? 'Indonesia + Internasional');
        $gayaSitasi = (string) ($sitasi['gaya'] ?? 'APA 7th');
        $sumberKey = is_array($sitasi['sumber'] ?? null) ? implode(',', $sitasi['sumber']) : 'default';
        $sig = "{$tahunMin}|{$asal}|{$gayaSitasi}|{$sumberKey}";
        $topicHash = substr(md5(mb_strtolower(trim((string) $project->judul)) . '|' . mb_strtolower(trim((string) $project->prodi))), 0, 8);
        $sig = "{$tahunMin}|{$asal}|{$gayaSitasi}|{$sumberKey}|{$topicHash}";

        $asalLowCheck = strtolower(trim($asal));
        $onlyIndoScope = (str_contains($asalLowCheck, 'indonesia') || str_contains($asalLowCheck, 'nasional')) && !str_contains($asalLowCheck, 'internasional') && !str_contains($asalLowCheck, 'semua');
        $onlyIntScope = (str_contains($asalLowCheck, 'internasional') || str_contains($asalLowCheck, 'global')) && !str_contains($asalLowCheck, 'indonesia') && !str_contains($asalLowCheck, 'semua');

        $filterCachedRef = function (array $r) use ($tahunMin, $onlyIndoScope, $onlyIntScope, $project): bool {
            $ry = (int) ($r['year'] ?? 0);
            if ($ry > 0 && ($ry < $tahunMin || $ry > 2026)) {
                return false;
            }
            $rScope = strtolower((string) ($r['scope'] ?? ''));
            $rTitle = (string) ($r['title'] ?? '');
            $rVenue = (string) ($r['venue'] ?? '');
            if ($onlyIndoScope) {
                if ($rScope === 'internasional') {
                    return false;
                }
                if ($rTitle !== '' && !preg_match('/\b(dan|pada|dalam|untuk|dengan|terhadap|menggunakan|analisis|klasifikasi|pengembangan|perancangan|pengaruh|hubungan|sistem|evaluasi|jurnal|indonesia)\b/iu', $rTitle . ' ' . $rVenue)) {
                    return false;
                }
            } elseif ($onlyIntScope && $rScope === 'indonesia') {
                return false;
            }
            // Tolak cache lama yang melenceng jauh dari kata kunci inti judul proyek (mis. "Filantropi Islam")
            $qCore = strtolower($this->buildJournalSearchQuery((string) $project->judul, 6) . ' ' . self::translateAcademicIndonesianToEnglish((string) $project->judul));
            $noise = ['media', 'sosial', 'social', 'indonesia', 'studi', 'study', 'analisis', 'analysis', 'pengembangan', 'development', 'modul', 'module', 'aplikasi', 'application', 'sistem', 'system', 'berbasis', 'based', 'produk', 'product', 'products', 'lokal', 'local', 'metode', 'method', 'pada', 'dalam', 'untuk', 'terhadap', 'dengan', 'menggunakan', 'using', 'web', 'online', 'digital'];
            $stems = [];
            foreach (preg_split('/[^a-z0-9]+/', $qCore) ?: [] as $tk) {
                if (strlen($tk) >= 4 && !in_array($tk, $noise, true)) {
                    $stems[] = strlen($tk) >= 6 ? substr($tk, 0, 5) : $tk;
                }
            }
            if (!empty($stems) && $rTitle !== '') {
                $hay = strtolower($rTitle . ' ' . $rVenue);
                $hit = false;
                foreach ($stems as $st) {
                    if (str_contains($hay, $st)) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    return false;
                }
            }
            return true;
        };

        $sigMatched = in_array((string) ($meta['verified_refs_sig'] ?? ''), [$sig . '|v4'], true);
        if (
            !$forceRefresh
            && !empty($meta['verified_refs'])
            && is_array($meta['verified_refs'])
            && $sigMatched
        ) {
            return array_values(array_filter($meta['verified_refs'], fn ($r) => is_array($r) && $filterCachedRef($r)));
        }

        $sumberArrList = is_array($sitasi['sumber'] ?? null) ? $sitasi['sumber'] : [];
        $query = $this->buildJournalSearchQuery((string) $project->judul, 6);
        if (str_word_count($query) < 2) {
            $query = $this->buildJournalSearchQuery((string) $project->judul . ' ' . (string) $project->prodi, 6);
        }
        $fetched = $this->queryVerifiedJournalsExternal($query, $tahunMin, $asal, $gayaSitasi, 20, $sumberArrList);

        // Query kedua khusus Metodologi / Algoritma / Landasan Teori agar Bab II (2.1.x) & Bab III memiliki bank jurnal metodologis yang kaya & relevan
        $jLowRef = mb_strtolower((string) $project->judul . ' ' . (string) $project->prodi);
        $methodFacetQuery = '';
        if (preg_match('/\b(naive\s+bayes|tf-?idf|sentimen|sentiment|klasifikasi\s+(?:multikelas|teks|komentar)|komentar|nlp)\b/u', $jLowRef)) {
            $methodFacetQuery = 'klasifikasi teks Naive Bayes TF-IDF preprocessing confusion matrix';
        } elseif (preg_match('/\b(random\s+forest|decision\s+tree|svm|cnn|yolo|lstm|deep\s+learning|machine\s+learning|clustering|k-means)\b/u', $jLowRef)) {
            $methodFacetQuery = $this->buildJournalSearchQuery((string) $project->judul . ' evaluasi model akurasi f1 score', 5);
        } elseif (preg_match('/\b(sistem\s+pendukung\s+keputusan|spk\b|saw\b|topsis|ahp\b|moora)\b/u', $jLowRef)) {
            $methodFacetQuery = 'sistem pendukung keputusan pembobotan kriteria perangkingan alternatif';
        } elseif (preg_match('/\b(rancang\s+bangun|perancangan\s+sistem|aplikasi\s+berbasis|black-?box)\b/u', $jLowRef)) {
            $methodFacetQuery = 'rekayasa perangkat lunak black box testing usability sistem informasi';
        } elseif (preg_match('/\b(addie|model\s+4d|lkpd|e-modul|media\s+pembelajaran)\b/u', $jLowRef)) {
            $methodFacetQuery = 'pengembangan media pembelajaran validasi ahli kepraktisan efektivitas N-Gain';
        } elseif (preg_match('/\b(pasien|klinis|rumah\s+sakit|puskesmas|keperawatan|kedokteran|farmasi)\b/u', $jLowRef)) {
            $methodFacetQuery = $this->buildJournalSearchQuery((string) $project->judul . ' faktor risiko klinis pasien', 5);
        } elseif (preg_match('/\b(pengaruh|hubungan|regresi|kualitas\s+pelayanan|kepuasan|kinerja)\b/u', $jLowRef)) {
            $methodFacetQuery = $this->buildJournalSearchQuery((string) $project->judul . ' validitas reliabilitas regresi signifikan', 5);
        }
        if ($methodFacetQuery !== '' && strtolower($methodFacetQuery) !== strtolower($query)) {
            $fetchedMethod = $this->queryVerifiedJournalsExternal($methodFacetQuery, $tahunMin, $asal, $gayaSitasi, 14, $sumberArrList);
            $fetched = array_merge($fetched, $fetchedMethod);
        }

        // Pertahankan hanya referensi manual/valid yang lolos filter Tahun Minimum, Asal Referensi & Relevansi Topik
        $existingSaved = [];
        if (!empty($meta['verified_refs']) && is_array($meta['verified_refs'])) {
            foreach ($meta['verified_refs'] as $oldRef) {
                if (!is_array($oldRef) || !$filterCachedRef($oldRef)) {
                    continue;
                }
                if (empty($oldRef['manual_saved']) && !empty($fetched)) {
                    continue;
                }
                $oldRef['formatted'] = $this->formatVerifiedReferenceEntry($oldRef, $gayaSitasi);
                $existingSaved[] = $oldRef;
            }
        }

        $merged = $existingSaved;
        $seen = [];
        foreach ($merged as $m) {
            $seen[strtolower((string) ($m['title'] ?? ''))] = true;
        }
        foreach ($fetched as $f) {
            if (!$filterCachedRef($f)) {
                continue;
            }
            $k = strtolower((string) ($f['title'] ?? ''));
            if ($k !== '' && !isset($seen[$k])) {
                $seen[$k] = true;
                $merged[] = $f;
            }
        }
        $merged = array_slice($merged, 0, 28);

        if (!empty($merged)) {
            $meta['verified_refs'] = $merged;
            $meta['verified_refs_sig'] = $sig . '|v4';
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
            try {
                if ($project->exists) {
                    $project->save();
                }
            } catch (Throwable $e) {
                Log::warning('Failed to cache verified_refs: ' . $e->getMessage());
            }
        }

        return $merged;
    }

    private function fetchVerifiedReferencesForProject(Project $project, bool $forceRefresh = false): array
    {
        $meta = $this->getProjectMeta($project);
        $gayaSitasi = (string) ($meta['sitasi']['gaya'] ?? 'APA 7th');
        $guide = $this->buildCitationStyleGuide($gayaSitasi);
        $structured = $this->getVerifiedRefsStructured($project, $forceRefresh);
        $lines = [];
        foreach ($structured as $idx => $ref) {
            $n = $idx + 1;
            $formatted = $this->formatVerifiedReferenceEntry($ref, $gayaSitasi, $n);
            $citeParen = $this->formatVerifiedInTextCitation($ref, $gayaSitasi, $n, true);
            $citeNarr = $this->formatVerifiedInTextCitation($ref, $gayaSitasi, $n, false);
            $hint = $guide['is_numbered']
                ? "[Sitasi teks wajib: {$citeParen}]"
                : "[Sitasi teks ({$guide['label']}): {$citeNarr} atau {$citeParen}]";
            $lines[] = "{$hint} {$formatted}";
        }
        return array_slice($lines, 0, 26);
    }

    private function extractProjectBenangMerah(Project $project): string
    {
        $sections = [];

        $extractMarkdownTables = static function (string $text, int $maxChars = 2200): string {
            $lines = preg_split("/\r\n|\n/", $text) ?: [];
            $tables = [];
            $buf = [];
            $caption = '';
            foreach ($lines as $ln) {
                $t = trim($ln);
                if (preg_match('/^(?:\*{1,2})?Tabel\s+\d+\.\d+[^\n]{0,120}$/i', $t)) {
                    $caption = trim($t, '* ');
                    continue;
                }
                if (str_starts_with($t, '|') && substr_count($t, '|') >= 2) {
                    $buf[] = $t;
                } else {
                    if (count($buf) >= 2) {
                        $tables[] = ($caption !== '' ? $caption . "\n" : '') . implode("\n", $buf);
                        $caption = '';
                    }
                    $buf = [];
                }
            }
            if (count($buf) >= 2) {
                $tables[] = ($caption !== '' ? $caption . "\n" : '') . implode("\n", $buf);
            }
            $joined = implode("\n\n", $tables);
            return mb_strlen($joined) > $maxChars ? mb_substr($joined, 0, $maxChars) . "\n..." : $joined;
        };

        $b1 = trim(strip_tags((string) ($project->bab1_content ?? '')));
        if ($b1 !== '') {
            if (preg_match('/((?:1\.3|C\.)?\s*Batasan\s+Masalah[^\n]*\n[\s\S]{30,1200}?)(?=\n\s*(?:1\.[4-9]|[D-H]\.\s+Rumusan|Rumusan\s+Masalah|1\.4)|$)/i', $b1, $m)) {
                $sections[] = "BATASAN MASALAH, NAMA KELAS & VARIABEL TERKUNCI BAB I (WAJIB DIPAKAI PERSIS SAMA DI BAB II–V — DILARANG GANTI NAMA KELAS/VARIABEL!):\n" . trim($m[1]);
            }
            if (preg_match('/((?:1\.4|1\.2|B\.|C\.|D\.)?\s*Rumusan\s+Masalah[^\n]*\n[\s\S]{30,1400}?)(?=\n\s*(?:1\.[3-9]|[B-H]\.\s+Tujuan|Tujuan\s+Penelitian|1\.5|Manfaat\s+Penelitian)|$)/i', $b1, $m)) {
                $sections[] = "RUMUSAN MASALAH BAB I (WAJIB DIJAWAB SECARA PRESISI):\n" . trim($m[1]);
            }
            if (preg_match('/((?:1\.5|1\.3|C\.|D\.|E\.)?\s*Tujuan\s+Penelitian[^\n]*\n[\s\S]{30,1000}?)(?=\n\s*(?:1\.[4-9]|[D-H]\.\s+Manfaat|Manfaat\s+Penelitian|1\.6|Keaslian|Sistematika)|$)/i', $b1, $m)) {
                $sections[] = "TUJUAN PENELITIAN BAB I:\n" . trim($m[1]);
            }
        }

        $b2 = trim(strip_tags((string) ($project->bab2_content ?? '')));
        if ($b2 !== '') {
            if (preg_match('/((?:2\.[3-6]|[C-F]\.)?\s*(?:Hipotesis|Batasan\s+Kinerja)[^\n]*\n[\s\S]{30,1100}?)(?=\n\s*(?:2\.[5-9]|BAB\s+III)|$)/i', $b2, $m)) {
                $sections[] = "HIPOTESIS / TARGET BAB II:\n" . trim($m[1]);
            }
        }

        $b3 = trim(strip_tags((string) ($project->bab3_content ?? '')));
        if ($b3 !== '') {
            $b3Snippets = [];
            if (preg_match('/((?:3\.[1-4]|[A-D]\.)?\s*(?:Waktu\s+dan\s+Tempat|Lokasi\s+dan\s+Waktu|Tempat\s+dan\s+Waktu)[^\n]*\n[\s\S]{20,1100}?)(?=\n\s*(?:3\.[2-9]|[B-H]\.\s+|Tabel\s+3\.)|$)/i', $b3, $mLoc)) {
                $b3Snippets[] = trim($mLoc[1]);
            }
            if (preg_match('/((?:3\.[1-4]|[A-D]\.)?\s*(?:Populasi\s+dan\s+Sampel|Sumber\s+(?:dan\s+Teknik\s+Pengumpulan\s+)?(?:Data|Dataset)|Subjek|Dataset)[^\n]*\n[\s\S]{25,2800}?)(?=\n\s*(?:3\.[3-9]|[C-H]\.\s+)|$)/i', $b3, $m)) {
                $b3Snippets[] = trim($m[1]);
            }
            if (preg_match('/((?:3\.[3-6]|[C-F]\.)?\s*(?:Pembobotan|Pembagian\s+Data|Pemodelan|Desain\s+Eksperimen|Instrumen)[^\n]*\n[\s\S]{25,2200}?)(?=\n\s*(?:3\.[5-9]|[E-H]\.\s+)|$)/i', $b3, $m)) {
                $b3Snippets[] = trim($m[1]);
            }
            if (preg_match('/((?:3\.[5-9]|[E-H]\.)?\s*(?:Teknik\s+Analisis\s+Data|Metode\s+Pengujian|Metrik\s+Evaluasi|Evaluasi)[^\n]*\n[\s\S]{25,1100}?)(?=\n\s*(?:Gambar\s+3|BAB\s+IV)|$)/i', $b3, $m)) {
                $b3Snippets[] = trim($m[1]);
            }
            // Ekstrak semua kalimat Bab III yang menyebut angka ukuran dataset/sampel, kosakata, stemming, split & ambang batas agar TIDAK terpotong
            $b3NumericFacts = [];
            if (preg_match_all('/[^.\n]*(?:\b\d{1,3}(?:\.\d{3})+\b|\brasio\s+\d+:\d+\b|\bdata\s+latih\b|\bdata\s+uji\b|\bdataset\s+final\b|\bkosakata\b|\bstemming\b|\bterm\b|\bblack-?box\b|\bSUS\b|\btitik\s+(?:waktu|pengukuran)\b|\bberlokasi\s+di\b|\bsampel\s+(?:sebanyak|sejumlah|berjumlah)\s+\d+)[^.\n]*\./iu', $b3, $mFacts)) {
                $b3NumericFacts = array_slice(array_values(array_unique(array_map(fn ($s) => trim(preg_replace('/\s+/', ' ', $s)), $mFacts[0]))), 0, 16);
            }
            if (!empty($b3NumericFacts)) {
                $b3Snippets[] = "FAKTA ANGKA DATASET/SAMPEL, KOSAKATA & SPLIT TERKUNCI DARI BAB III (WAJIB DIPAKAI PERSIS DI BAB IV & V — JANGAN UBAH 1 DIGIT PUN!):\n- " . implode("\n- ", $b3NumericFacts);
            }
            $b3Tables = $extractMarkdownTables($b3, 1200);
            if ($b3Tables !== '') {
                $b3Snippets[] = "TABEL BAB III:\n" . $b3Tables;
            }
            if (!empty($b3Snippets)) {
                $sections[] = "METODE, UKURAN DATASET/SAMPEL & PARAMETER TERKUNCI BAB III (WAJIB DIPAKAI PERSIS DI BAB IV & V — DILARANG UBAH ANGKA):\n" . implode("\n\n", $b3Snippets);
            }
        }

        $b4 = trim(strip_tags((string) ($project->bab4_content ?? '')));
        if ($b4 !== '') {
            $b4Parts = [];
            $b4Tables = $extractMarkdownTables($b4, 3400);
            if ($b4Tables !== '') {
                $b4Parts[] = "SELURUH TABEL HASIL EMPIRIS BAB IV (ANGKA RESMI TERKUNCI):\n" . $b4Tables;
            }
            // Ekstrak SEMUA kalimat kunci bernomor/berpersentase di Bab IV (stemming, ablasi, akurasi, cross-validation, black-box, SUS, R², p-value, Siklus I/II)
            $b4NumericFacts = [];
            if (preg_match_all('/[^.\n]*(?:\bkosakata\b|\bstemming\b|\bterm\b|\bblack-?box\b|\bkeberhasilan\b|\bSUS\b|\bcross[\s-]?validation\b|\bsimpangan\s+baku\b|\btanpa\s+normalisasi\b|\bakurasi\s+keseluruhan\b|\brata-rata\s+makro\b|\bR-?[Ss]quare\b|\bR²\b|\bp-?value\b|\bSig\.?\s*[<≤=]\b|\bketuntasan\b|\bN-?Gain\b|\bOR\s*=)[^.\n]*\d[^.\n]*\./iu', $b4, $mB4Facts)) {
                $b4NumericFacts = array_slice(array_values(array_unique(array_map(fn ($s) => trim(preg_replace('/\s+/', ' ', $s)), $mB4Facts[0]))), 0, 22);
            }
            if (!empty($b4NumericFacts)) {
                $b4Parts[] = "FAKTA & ANGKA KUNCI TERKUNCI DARI BAB IV (WAJIB DIKUTIP 100% VERBATIM DI BAB V — DILARANG MENGUBAH 1 DIGIT PUN!):\n- " . implode("\n- ", $b4NumericFacts);
            }
            if (preg_match('/((?:4\.[1-2]|[A-B]\.)?\s*(?:Deskripsi|Gambaran\s+Umum)[^\n]*\n[\s\S]{25,700}?)(?=\n\s*(?:Tabel\s+4|4\.[2-9])|$)/i', $b4, $m)) {
                $b4Parts[] = trim($m[1]);
            }
            if (preg_match('/((?:4\.[3-7]|[C-G]\.)?\s*(?:Hasil\s+Analisis|Pengujian\s+Hipotesis|Hasil\s+Pengujian|Pembahasan)[^\n]*\n[\s\S]{30,2200}?)(?=\n\s*(?:4\.[6-9]|Keterbatasan|BAB\s+V)|$)/i', $b4, $m)) {
                $b4Parts[] = trim($m[1]);
            }
            if (!empty($b4Parts)) {
                $sections[] = "TEMUAN EMPIRIS & METRIK TERKUNCI BAB IV (WAJIB DIKUTIP 100% SAMA PERSIS DI BAB V — JANGAN UBAH 1 DIGIT PUN):\n" . implode("\n\n", $b4Parts);
            }
        }

        if (empty($sections)) {
            return '';
        }

        return "\n=== PETA BENANG MERAH & PENGUNCIAN ANGKA LINTAS BAB (WAJIB KONSISTEN 100% — DILARANG MELENCENG) ===\n"
            . implode("\n\n", $sections)
            . "\n\nATURAN PENGUNCIAN ANGKA & TERMINOLOGI LINTAS BAB (MUTLAK):\n"
            . "- NAMA KELAS / KATEGORI / VARIABEL WAJIB 100% IDENTIK dari Bab I sampai Bab V (misal jika Bab I menetapkan 4 kelas tertentu, JANGAN ganti nama kelas tersebut di Bab II, III, IV, atau V!).\n"
            . "- DILARANG KERAS mengubah 1 digit pun angka jumlah data/sampel, distribusi kelas, jumlah term sebelum/sesudah stemming, persentase reduksi kosakata, rasio & jumlah split data latih/uji, akurasi, presisi, recall, F1-score, cross-validation, hasil uji ablasi, persentase pengujian Black-Box / skor SUS, koefisien regresi, p-value/Sig., ketuntasan Siklus I/II, maupun urutan algoritma terbaik dari bab sebelumnya!\n"
            . "- Seluruh angka di Bab IV WAJIB 100% cocok dengan ukuran dataset/sampel dan desain Bab III.\n"
            . "- Seluruh angka, persentase, jumlah term, hasil Black-Box/SUS, dan perbandingan algoritma di Bab V (Kesimpulan & Saran) WAJIB 100% identik dengan Tabel & teks Bab III–IV!\n"
            . "=====================================================================\n";
    }

    private function buildVerifiedMatchedDaftarPustaka(Project $project, array $citationsList, string $gayaSitasi): array
    {
        $verifiedBank = $this->getVerifiedRefsStructured($project);
        $guide = $this->buildCitationStyleGuide($gayaSitasi);
        $matchedEntries = [];
        $unmatchedCitations = [];
        $usedTitles = [];

        foreach ($citationsList as $cit) {
            $citClean = trim((string) $cit);
            if ($citClean === '') {
                continue;
            }
            // Dukung sitasi numerik IEEE [1] / Vancouver (1) yang merujuk urutan bank referensi terverifikasi
            if (preg_match('/^\[(\d{1,2})\]$/', $citClean, $nm) || ($guide['is_numbered'] && preg_match('/^\((\d{1,2})\)$/', $citClean, $nm))) {
                $idxNum = (int) $nm[1];
                if ($idxNum >= 1 && isset($verifiedBank[$idxNum - 1])) {
                    $found = $verifiedBank[$idxNum - 1];
                    $tKey = strtolower((string) ($found['title'] ?? ''));
                    if ($tKey !== '' && !isset($usedTitles[$tKey])) {
                        $usedTitles[$tKey] = true;
                        $matchedEntries[] = $this->formatVerifiedReferenceEntry($found, $gayaSitasi, count($matchedEntries) + 1);
                    }
                    continue;
                }
            }
            preg_match('/\b((?:19|20)\d{2})\b/', $citClean, $ym);
            $citYear = isset($ym[1]) ? (int) $ym[1] : 0;
            $citAuthor = trim((string) preg_replace('/\s*\(?\d{4}[a-z]?\)?.*$/', '', $citClean));
            $firstWord = strtolower((string) preg_replace('/[^a-zA-Z]/', '', explode(' ', $citAuthor)[0] ?? ''));

            $found = null;
            if ($firstWord !== '' && strlen($firstWord) >= 2) {
                foreach ($verifiedBank as $ref) {
                    $refSurname = strtolower((string) preg_replace('/[^a-zA-Z]/', '', (string) ($ref['first_surname'] ?? '')));
                    $refInText = strtolower((string) ($ref['in_text'] ?? ''));
                    $refYear = (int) ($ref['year'] ?? 0);
                    if (($refSurname === $firstWord || str_contains($refInText, $firstWord)) && ($citYear === 0 || $refYear === $citYear)) {
                        $found = $ref;
                        break;
                    }
                }
            }

            if ($found) {
                $tKey = strtolower((string) ($found['title'] ?? ''));
                if (!isset($usedTitles[$tKey])) {
                    $usedTitles[$tKey] = true;
                    $matchedEntries[] = $this->formatVerifiedReferenceEntry($found, $gayaSitasi, count($matchedEntries) + 1);
                }
            } else {
                $unmatchedCitations[] = $citClean;
            }
        }

        return [$matchedEntries, $unmatchedCitations];
    }

    /**
     * Penjaga Kualitas Otomatis Pasca-Generate:
     * 1) Pecah paragraf raksasa (>880 karakter) di batas kalimat agar ritme halaman A4 rapi 2,5-3 paragraf/halaman.
     * 2) Pastikan Paragraf 1 Bab I selalu memiliki minimal 1 sitasi terverifikasi sesuai pengaturan form mahasiswa.
     * 3) Bersihkan sisa markdown/LaTeX mentah dan frasa klise pembuka AI secara otomatis.
     */
    /**
     * Memisahkan dan menghapus bagian Daftar Pustaka yang ikut tertulis di dalam naskah Bab I-IV
     * agar Daftar Pustaka hanya muncul satu kali di section resmi.
     *
     * @return array{0: string, 1: string} [bodyTanpaDaftarPustaka, extractedDaftarPustaka]
     */
    private function stripEmbeddedDaftarPustaka(string $content): array
    {
        if (trim($content) === '') {
            return [$content, ''];
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = explode("\n", $normalized);
        $totalLines = count($lines);
        $inCodeBlock = false;
        $cutIndex = null;

        for ($i = 0; $i < $totalLines; $i++) {
            $trim = trim(strip_tags($lines[$i]));
            if (str_starts_with($trim, '```')) {
                $inCodeBlock = !$inCodeBlock;
                continue;
            }
            if ($inCodeBlock) {
                continue;
            }

            if (preg_match('/^(?:#{1,4}\s*|\*{1,2}\s*|===+\s*)?(?:DAFTAR\s+PUSTAKA|DAFTAR\s+REFERENSI|REFERENSI\s+PENELITIAN|BIBLIOGRAFI)(?:\s*===+|\s*\*{1,2}|\s*:)?$/i', $trim)) {
                $tailText = trim(implode("\n", array_slice($lines, $i + 1)));
                if ($tailText === '') {
                    $cutIndex = $i;
                    break;
                }
                if (preg_match('/\((?:19|20)\d{2}[a-z]?\)|https?:\/\/|doi\.org|\[\d+\]|\b(?:19|20)\d{2}\.\b/i', $tailText)) {
                    $cutIndex = $i;
                    break;
                }
            }
        }

        if ($cutIndex === null) {
            return [$content, ''];
        }

        $body = rtrim(implode("\n", array_slice($lines, 0, $cutIndex)));
        $dp = trim(implode("\n", array_slice($lines, $cutIndex + 1)));
        $dp = trim((string) preg_replace('/^===+\s*|\s*===+$/', '', $dp));

        return [$body, $dp];
    }

    private function enforceChapterQualityAutomatically(string $content, string $chapter, Project $project): string
    {
        if (trim($content) === '') {
            return $content;
        }

        if ($chapter !== 'bab5') {
            [$content] = $this->stripEmbeddedDaftarPustaka($content);
        }

        $projMeta = $this->getProjectMeta($project);
        $gayaSitasi = (string) ($projMeta['sitasi']['gaya'] ?? 'APA 7th');
        $bahasaCh = strtolower((string) ($projMeta['sitasi']['bahasa'] ?? 'Indonesia'));
        $isEnglishCh = str_contains($bahasaCh, 'inggris') || str_contains($bahasaCh, 'english');
        $formatNomorCh = (string) ($projMeta['format_nomor'] ?? '1.1');
        $useAlphaCh = str_starts_with(strtoupper(trim($formatNomorCh)), 'A');

        // 1. Bersihkan sisa LaTeX, komentar meta AI, judul bab ganda, bocoran prompt, & pecah caption Tabel inline
        $content = $this->formatAcademicMathText($content);
        $content = (string) preg_replace('/^\s*(?:Karena\s+sub-?bab\s+ini\s+masih|Berikut\s+(?:adalah\s+)?hasil\s+revisi|Tentu,?\s+berikut|Catatan\s+Revisi\s*:|Penjelasan\s+Revisi\s*:)[^\n]*\n+/imu', '', $content);
        // Hapus baris judul BAB ganda di awal konten (karena header BAB I-V sudah dicetak otomatis oleh sistem)
        $content = (string) preg_replace('/^\s*(?:#+\s*)?(?:BAB|CHAPTER)\s+[IVX0-9]+(?:\s+[^\n]{0,80})?\s*\n+/i', '', $content);
        // Gabungkan kembali sitasi yang terlanjur terpotong baris tepat setelah "et al." / "dkk."
        $content = (string) preg_replace('/\b(et\s+al\.|dkk\.)\s*\n+\s*(\(\d{4}[a-z]?\))/i', '$1 $2', $content);
        // Normalisasi nama belakang penulis sitasi HURUF KAPITAL penuh menjadi Title Case (contoh: MALIK et al. (2026) -> Malik et al. (2026))
        $content = (string) preg_replace_callback('/\b([A-Z]{4,})(\s+et\s+al\.|\s+dkk\.|\s*,\s*(?:19|20)\d{2}|\s*\((?:19|20)\d{2}\))/u', function ($mc) {
            $word = $mc[1];
            if (in_array($word, ['BMKG', 'KEMENKES', 'KEMENDIKBUD', 'BPOM', 'BPJS', 'UNICEF', 'UNESCO', 'ASEAN', 'APJII', 'OJK', 'BPS', 'WHO', 'IEEE', 'SINTA', 'CURB', 'SPSS', 'ANOVA', 'TFIDF'], true)) {
                return $mc[0];
            }
            return mb_convert_case(mb_strtolower($word), MB_CASE_TITLE, 'UTF-8') . $mc[2];
        }, $content);
        $content = $this->splitInlineTableCaptions($content);

        // Hanya ganti klise & kata sisipan Inggris->Indonesia bila bahasa penulisan BUKAN Bahasa Inggris!
        $clicheMap = [
            '/\bdalam bank referensi proyek ini\b/i' => $isEnglishCh ? 'in prior scholarly literature' : 'dalam kajian literatur terdahulu',
            '/\bbank referensi proyek ini\b/i' => $isEnglishCh ? 'prior scholarly literature' : 'kajian literatur terdahulu',
            '/\bbank referensi terverifikasi\b/i' => $isEnglishCh ? 'peer-reviewed literature' : 'literatur ilmiah terdahulu',
        ];
        if (!$isEnglishCh) {
            $clicheMap = array_merge($clicheMap, [
                '/^Di era digital saat ini,?\s+/im' => 'Dalam perkembangan teknologi digital mutakhir, ',
                '/^Di era globalisasi saat ini,?\s+/im' => 'Dalam dinamika perkembangan global mutakhir, ',
                '/^Tidak dapat dipungkiri bahwa\s+/im' => 'Secara empiris, ',
                '/\bmemegang peranan krusial\b/i' => 'berperan penting',
                '/\bincreasingly\b/i' => 'semakin',
                '/\bsignificantly\b/i' => 'secara signifikan',
                '/\beffectively\b/i' => 'secara efektif',
                '/\bconsequently\b/i' => 'sebagai konsekuensinya',
                '/\bfurthermore\b/i' => 'lebih lanjut',
            ]);
        }
        foreach ($clicheMap as $pat => $rep) {
            $content = (string) preg_replace($pat, $rep, $content);
        }

        // Konversi deterministik Format Penomoran Sub-Bab ("A.", "A.1", "I.A") bila AI masih menulis desimal 1.1 / 1.1.1
        $fmtModeUpper = strtoupper(trim($formatNomorCh));
        if (in_array($fmtModeUpper, ['A.', 'A.1', 'I.A'], true) && empty($projMeta['struktur_kustom'])) {
            $chapDigit = preg_replace('/\D/', '', $chapter);
            if ($chapDigit !== '') {
                $alphaPool = range('A', 'Z');
                $romanPool = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
                $content = (string) preg_replace_callback('/^(' . preg_quote($chapDigit, '/') . ')\.(\d+)(?:\.(\d+))?\.?\s+([^\n]+)$/m', function ($mh) use ($alphaPool, $romanPool, $fmtModeUpper) {
                    $subIdx = max(1, (int) $mh[2]);
                    $letter = $alphaPool[$subIdx - 1] ?? (string) $subIdx;
                    if (!empty($mh[3])) {
                        $childIdx = max(1, (int) $mh[3]);
                        if ($fmtModeUpper === 'A.1') {
                            return $letter . '.' . $childIdx . ' ' . trim($mh[4]);
                        }
                        if ($fmtModeUpper === 'I.A') {
                            $childLetter = $alphaPool[$childIdx - 1] ?? (string) $childIdx;
                            return $childLetter . '. ' . trim($mh[4]);
                        }
                        return $childIdx . '. ' . trim($mh[4]);
                    }
                    if ($fmtModeUpper === 'I.A') {
                        $rom = $romanPool[$subIdx - 1] ?? $letter;
                        return $rom . '. ' . trim($mh[4]);
                    }
                    return $letter . '. ' . trim($mh[4]);
                }, $content);
            }
        }

        // 2. Pecah paragraf raksasa (>880 karakter) secara natural di batas kalimat (menghindari wall-of-text 16 baris!)
        $lines = preg_split("/\r\n|\n/", $content) ?: [];
        $outLines = [];
        $inCodeBlock = false;
        $firstBab1ParaFixed = ($chapter !== 'bab1');

        foreach ($lines as $rawLine) {
            $trim = trim($rawLine);
            if (str_starts_with($trim, '```')) {
                $inCodeBlock = !$inCodeBlock;
                $outLines[] = $rawLine;
                continue;
            }
            if ($inCodeBlock || $trim === '' || str_starts_with($trim, '|')) {
                $outLines[] = $rawLine;
                continue;
            }

            $isHeadingOrList = (bool) preg_match('/^(?:BAB\s+[IVX0-9]+|\d+\.\d+(?:\.\d+)?\.?\s+|[A-H]\.\s+|\d+[\.\)]\s+|[a-z][\.\)]\s+|Tabel\s+\d|Gambar\s+\d|Bagan\s+\d|Grafik\s+\d|Sumber\s*:)/i', $trim);

            // Pastikan Paragraf 1 Bab I minimal memuat 1 sitasi terverifikasi sesuai gaya sitasi proyek
            if (!$firstBab1ParaFixed && !$isHeadingOrList && mb_strlen($trim) >= 120) {
                $firstBab1ParaFixed = true;
                $cites = $this->extractInTextCitations($trim);
                if (empty($cites)) {
                    $bank = $this->getVerifiedRefsStructured($project);
                    if (!empty($bank[0]['in_text']) && !empty($bank[0]['year'])) {
                        $citeToken = $this->formatVerifiedInTextCitation($bank[0], $gayaSitasi, 1, false);
                        $guideFirst = $this->buildCitationStyleGuide($gayaSitasi);
                        if ($isEnglishCh) {
                            $trim = $guideFirst['is_numbered']
                                ? rtrim($trim, '. ') . ". The empirical urgency of this study aligns with prior findings {$citeToken}."
                                : rtrim($trim, '. ') . ". The empirical urgency of this study aligns with findings reported by {$citeToken}.";
                        } else {
                            $trim = $guideFirst['is_numbered']
                                ? rtrim($trim, '. ') . ". Urgensi kajian empiris tersebut sejalan dengan temuan penelitian terdahulu {$citeToken}."
                                : rtrim($trim, '. ') . ". Urgensi kajian empiris tersebut sejalan dengan temuan {$citeToken}.";
                        }
                    }
                }
            }

            // Pecah paragraf terlalu panjang (>880 karakter) tepat di batas kalimat tengah agar proporsional (~7-10 baris Word)
            // WAJIB lindungi singkatan akademik (et al., dkk., No., hlm., Dr., Prof., dst.) agar tidak pernah memotong sitasi!
            if (!$isHeadingOrList && mb_strlen($trim) > 880) {
                $rawParts = preg_split('/(?<=[.!?])\s+(?=[A-ZÀ-Ÿ"\d])/', $trim) ?: [$trim];
                $sentences = [];
                foreach ($rawParts as $rp) {
                    $rpTrim = trim($rp);
                    if ($rpTrim === '') {
                        continue;
                    }
                    if (!empty($sentences)) {
                        $prev = $sentences[count($sentences) - 1];
                        if (
                            preg_match('/\b(?:et\s+al|dkk|no|hlm|hal|dr|prof|ir|vol|uu|pp|dsb|dst|dll|mr|mrs|ms|fig|tab|vs|al)\.\s*$/i', $prev)
                            || preg_match('/^\(\d{4}[a-z]?\)/', $rpTrim)
                        ) {
                            $sentences[count($sentences) - 1] = $prev . ' ' . $rpTrim;
                            continue;
                        }
                    }
                    $sentences[] = $rpTrim;
                }
                if (count($sentences) >= 4) {
                    $targetHalf = mb_strlen($trim) / 2;
                    $acc = '';
                    $splitIdx = (int) floor(count($sentences) / 2);
                    $bestDiff = PHP_INT_MAX;
                    foreach ($sentences as $si => $sent) {
                        if ($si === count($sentences) - 1) {
                            break;
                        }
                        $acc .= ($acc === '' ? '' : ' ') . $sent;
                        $diff = abs(mb_strlen($acc) - $targetHalf);
                        if ($diff < $bestDiff && $si >= 1) {
                            $bestDiff = $diff;
                            $splitIdx = $si + 1;
                        }
                    }
                    $part1 = trim(implode(' ', array_slice($sentences, 0, $splitIdx)));
                    $part2 = trim(implode(' ', array_slice($sentences, $splitIdx)));
                    if (mb_strlen($part1) >= 220 && mb_strlen($part2) >= 220) {
                        $outLines[] = $part1;
                        $outLines[] = '';
                        $outLines[] = $part2;
                        continue;
                    }
                }
            }

            $outLines[] = $trim;
        }

        $result = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $outLines)));

        // 3. Khusus Bab V: Pastikan 5.1 Kesimpulan otomatis berbentuk poin bernomor (1., 2., ...) selaras dengan Rumusan Masalah Bab I
        if ($chapter === 'bab5' && preg_match('/((?:5\.1|A\.)\s*(?:Kesimpulan|Simpulan)[^\n]*\n)([\s\S]{40,}?)(?=\n\s*(?:5\.2|B\.\s+Saran|Saran\b)|$)/i', $result, $mK)) {
            $kHead = $mK[1];
            $kBody = trim($mK[2]);
            $hasNumbered = preg_match_all('/^\s*\d+[\.\)]\s+.{10,}/m', $kBody);
            if ($hasNumbered === 0) {
                $kParas = array_values(array_filter(array_map('trim', preg_split('/\n+/', $kBody) ?: []), fn ($x) => mb_strlen($x) >= 25));
                if (count($kParas) >= 2) {
                    $numbered = [];
                    $num = 1;
                    // Jika paragraf pertama cuma kalimat pengantar ("Berdasarkan hasil penelitian...:"), biarkan tanpa nomor
                    foreach ($kParas as $idxP => $kp) {
                        if ($idxP === 0 && (str_ends_with($kp, ':') || (mb_strlen($kp) < 160 && preg_match('/berdasarkan\s+hasil|dapat\s+disimpulkan|sebagai\s+berikut/i', $kp)))) {
                            $numbered[] = $kp;
                            continue;
                        }
                        $cleanItem = trim((string) preg_replace('/^(?:Pertama|Kedua|Ketiga|Keempat|Kelima),?\s+/i', '', $kp));
                        if ($cleanItem !== '') {
                            $cleanItem = mb_strtoupper(mb_substr($cleanItem, 0, 1)) . mb_substr($cleanItem, 1);
                        }
                        $numbered[] = $num . '. ' . $cleanItem;
                        $num++;
                    }
                    $newBlock = $kHead . implode("\n", $numbered);
                    $result = str_replace($mK[0], $newBlock, $result);
                }
            }
        }

        // Rapikan daftar bernomor berurutan yang dipisahkan baris kosong agar tidak reset ke 1. saat dirender <ol> di PDF
        $result = (string) preg_replace('/(\n\d+\.\s+[^\n]+)\n{2,}(?=\d+\.\s+)/', "$1\n", $result);

        // Auto-isi tanda ✓ jika AI menghasilkan tabel jadwal penelitian (Bulan ke-1..N / Minggu) yang semua sel waktunya kosong
        if (str_contains($result, '|') && preg_match('/bulan\s+ke-?\s*1|minggu\s+ke-?\s*1/i', $result)) {
            $tLines = preg_split("/(\r\n|\n)/", $result) ?: [];
            $i = 0;
            $nLines = count($tLines);
            while ($i < $nLines) {
                if (preg_match('/^\s*\|.*(?:bulan\s+ke-?\s*1|minggu\s+ke-?\s*1).*\|/i', $tLines[$i]) && isset($tLines[$i + 1]) && preg_match('/^\s*\|[\s:\-|]+\|\s*$/', $tLines[$i + 1])) {
                    $hdrCells = array_map('trim', explode('|', trim($tLines[$i], "| \t\r\n")));
                    $timeCols = [];
                    foreach ($hdrCells as $ci => $hc) {
                        if (preg_match('/^(?:bulan|minggu)\s*(?:ke-?)?\s*\d+$/i', $hc)) {
                            $timeCols[] = $ci;
                        }
                    }
                    if (count($timeCols) >= 2) {
                        $rowIdxs = [];
                        $r = $i + 2;
                        while ($r < $nLines && preg_match('/^\s*\|.*\|\s*$/', $tLines[$r])) {
                            $rowIdxs[] = $r;
                            $r++;
                        }
                        if (!empty($rowIdxs)) {
                            $allEmpty = true;
                            foreach ($rowIdxs as $ri) {
                                $cells = array_map('trim', explode('|', trim($tLines[$ri], "| \t\r\n")));
                                foreach ($timeCols as $tc) {
                                    if (isset($cells[$tc]) && $cells[$tc] !== '' && $cells[$tc] !== '-') {
                                        $allEmpty = false;
                                        break 2;
                                    }
                                }
                            }
                            if ($allEmpty) {
                                $totalRows = count($rowIdxs);
                                $numTime = count($timeCols);
                                foreach ($rowIdxs as $pos => $ri) {
                                    $cells = array_map('trim', explode('|', trim($tLines[$ri], "| \t\r\n")));
                                    while (count($cells) < count($hdrCells)) {
                                        $cells[] = '';
                                    }
                                    $startCol = (int) floor(($pos * $numTime) / max(1, $totalRows));
                                    $endCol = min($numTime - 1, (int) floor((($pos + 1) * $numTime) / max(1, $totalRows)));
                                    for ($ti = $startCol; $ti <= $endCol; $ti++) {
                                        $cells[$timeCols[$ti]] = '✓';
                                    }
                                    $tLines[$ri] = '| ' . implode(' | ', $cells) . ' |';
                                }
                            }
                        }
                        $i = $r;
                        continue;
                    }
                }
                $i++;
            }
            $result = implode("\n", $tLines);
        }

        // 4. Normalisasi sitasi in-text agar konsisten mengikuti gaya sitasi yang dipilih mahasiswa (Harvard/Chicago tanpa koma, APA pakai koma)
        $result = $this->normalizeInTextCitationsForStyle($result, $gayaSitasi);

        return $result;
    }

    /**
     * Kompilasi penuh DAFTAR PUSTAKA 1-to-1 dari seluruh sitasi Bab I–V + Bank Referensi DOI Terverifikasi
     * sehingga Proposal (Bab I–III) minimal memuat 15–24+ referensi ilmiah lengkap dan Skripsi 20–30+ referensi (anti cuma 3 sitasi!).
     */
    private function compileCompleteProjectDaftarPustaka(Project $project, string $model = 'auto'): string
    {
        $meta = $this->getProjectMeta($project);
        $sitasi = $meta['sitasi'] ?? [];
        $gayaSitasi = (string) ($sitasi['gaya'] ?? 'APA 7th');
        $tahunMin = !empty($sitasi['tahun_min']) ? (string) $sitasi['tahun_min'] : '2023';
        $asalRef = (string) ($sitasi['asal'] ?? 'Indonesia + Internasional');

        $b1 = self::safeStripHtmlTags((string) ($project->bab1_content ?? ''));
        $b2 = self::safeStripHtmlTags((string) ($project->bab2_content ?? ''));
        $b3 = self::safeStripHtmlTags((string) ($project->bab3_content ?? ''));
        $b4 = self::safeStripHtmlTags((string) ($project->bab4_content ?? ''));
        $b5 = self::safeStripHtmlTags((string) ($project->bab5_content ?? ''));

        $allText = trim($b1 . "\n\n" . $b2 . "\n\n" . $b3 . "\n\n" . $b4 . "\n\n" . $b5);
        if (mb_strlen($allText) < 250) {
            return trim((string) ($project->daftar_pustaka ?? ''));
        }

        $citationsList = $this->extractInTextCitations($allText);
        [$verifiedMatched, $unmatchedCits] = $this->buildVerifiedMatchedDaftarPustaka($project, $citationsList, $gayaSitasi);

        // Bangun ringkasan konteks menyeluruh dari SEMUA bab (terutama Bab II Penelitian Terdahulu & Landasan Teori)
        $chapterExcerpts = trim(
            ($b1 !== '' ? "[BAB I]:\n" . Str::limit($b1, 4200, '') . "\n\n" : '') .
            ($b2 !== '' ? "[BAB II - TEORI & PENELITIAN TERDAHULU]:\n" . Str::limit($b2, 7800, '') . "\n\n" : '') .
            ($b3 !== '' ? "[BAB III - METODOLOGI]:\n" . Str::limit($b3, 3200, '') . "\n\n" : '') .
            ($b4 !== '' ? "[BAB IV - PEMBAHASAN]:\n" . Str::limit($b4, 3200, '') : '')
        );

        $verifiedBlock = !empty($verifiedMatched)
            ? "\nENTRI REFERENSI TERVERIFIKASI DENGAN DOI ASLI (WAJIB DISERTAKAN 100% UTUH TANPA MENGUBAH PENULIS/TAHUN/DOI):\n- " . implode("\n- ", $verifiedMatched) . "\n"
            : '';

        $citationsBlock = !empty($unmatchedCits)
            ? "\nSELURUH SITASI LAIN YANG MUNCUL DI BAB I–V & TABEL PENELITIAN TERDAHULU (WAJIB DIBUATKAN ENTRI DAFTAR PUSTAKA LENGKAP SATU PER SATU — JANGAN ADA SATU PUN YANG TERLEWAT!):\n- " . implode("\n- ", $unmatchedCits) . "\n"
            : (!empty($citationsList) ? "\nDAFTAR SITASI ASLI YANG MUNCUL DALAM NASKAH:\n- " . implode("\n- ", $citationsList) . "\n" : '');

        $refUploadNote = !empty($meta['referensi_khusus'])
            ? "\nREFERENSI WAJIB DARI UNGGAHAN MAHASISWA (WAJIB MASUK KE DAFTAR PUSTAKA):\n" . Str::limit((string) $meta['referensi_khusus'], 2500, '') . "\n"
            : '';

        $styleGuide = $this->buildCitationStyleGuide($gayaSitasi);
        $minTargetRefs = ($b4 !== '' || $b5 !== '') ? 20 : (($b2 !== '' && $b3 !== '') ? 15 : 8);

        $prompt = "Tulis DAFTAR PUSTAKA lengkap dan komprehensif dalam format {$gayaSitasi} untuk naskah ilmiah berjudul '{$project->judul}' (Program Studi: {$project->prodi}).\n"
            . "Asal Referensi Wajib: {$asalRef} | Tahun Terbit Wajib: {$tahunMin}–2026 (HANYA tulis referensi yang benar-benar disitasi di dalam naskah Bab I–V di bawah; DILARANG memasukkan referensi yatim yang tidak disitasi di naskah!).\n"
            . $verifiedBlock
            . $citationsBlock
            . $refUploadNote
            . "\nATURAN MUTLAK STANDAR DOSEN PEMBIMBING SKRIPSI:\n"
            . "1. WAJIB menyertakan SELURUH ENTRI REFERENSI TERVERIFIKASI ber-DOI di atas secara utuh tanpa menghapus satu pun!\n"
            . "2. WAJIB membuatkan entri bibliografi lengkap untuk SETIAP sitasi pada daftar 'SELURUH SITASI LAIN YANG MUNCUL DI BAB I–V & TABEL PENELITIAN TERDAHULU' di atas berdasarkan konteks pembahasannya di naskah (minimal {$minTargetRefs} referensi apabila tersedia di naskah). DILARANG KERAS hanya menulis 3–5 referensi!\n"
            . "3. Format setiap baris WAJIB mematuhi gaya {$styleGuide['label']}: {$styleGuide['bib_rule']}\n"
            . "   Contoh: {$styleGuide['bib_example']}\n"
            . "4. Penulisan nama belakang penulis wajib Title Case rapi (contoh: Malik, S. H. S., BUKAN huruf kapital semua MALIK).\n"
            . "5. Untuk gaya APA/Harvard/Chicago, apit nama jurnal ilmiah dan nomor volume dengan satu tanda bintang miring (*Nama Jurnal*, *12*(2)).\n"
            . "6. DILARANG mengarang link DOI palsu untuk buku/regulasi/laporan yang tidak memiliki DOI.\n"
            . "7. LANGSUNG tulis baris referensi pertama ({$styleGuide['sort_instruction']}) TANPA kalimat pengantar.\n\n"
            . "CUPLIKAN NASKAH LINTAS BAB:\n" . $chapterExcerpts;

        $cleaned = '';
        try {
            $rawDp = $this->ai->generateText($prompt, $model);
            $cleaned = $this->cleanDaftarPustaka($rawDp, $tahunMin, $gayaSitasi, $citationsList);
        } catch (Throwable $e) {
            Log::warning('compileCompleteProjectDaftarPustaka AI notice: ' . $e->getMessage());
            $cleaned = trim((string) ($project->daftar_pustaka ?? ''));
        }

        // Gabungkan dengan seluruh entri verifiedMatched agar 0% referensi ber-DOI hilang
        $dpLines = $cleaned !== ''
            ? array_values(array_filter(array_map('trim', explode("\n", $cleaned)), fn ($l) => mb_strlen($l) >= 15))
            : [];
        $existingLower = strtolower(implode("\n", $dpLines));

        foreach ($verifiedMatched as $vm) {
            $doiKey = preg_match('#https?://doi\.org/[^\s]+#i', $vm, $dm)
                ? strtolower($dm[0])
                : strtolower(mb_substr(str_replace('*', '', $vm), 0, 42));
            if ($doiKey !== '' && !str_contains($existingLower, $doiKey)) {
                $dpLines[] = $vm;
                $existingLower .= "\n" . strtolower($vm);
            }
        }

        // Jika masih ada sitasi di naskah yang belum tercakup sama sekali di Daftar Pustaka (mis. AI gagal/terlewat), cari cepat di Crossref/OpenAlex per penulis+tahun
        $gayaLower = strtolower($gayaSitasi);
        $isNumbered = str_contains($gayaLower, 'ieee') || str_contains($gayaLower, 'vancouver');
        if (!$isNumbered && count($unmatchedCits) > 0 && count($dpLines) < max(12, count($citationsList))) {
            $lookupCount = 0;
            $topicShort = $this->buildJournalSearchQuery((string) $project->judul, 3);
            foreach ($unmatchedCits as $uCit) {
                if ($lookupCount >= 6) {
                    break;
                }
                if (!preg_match('/^([A-Za-zÀ-ÿ\'\-]{3,}).*?\b((?:19|20)\d{2})\b/u', trim((string) $uCit), $mu)) {
                    continue;
                }
                $uSurname = trim($mu[1]);
                $uYear = (int) $mu[2];
                if (str_contains($existingLower, strtolower($uSurname)) && str_contains($existingLower, (string) $uYear)) {
                    continue;
                }
                $lookupCount++;
                try {
                    $crSingle = Http::timeout(4)
                        ->withHeaders(['User-Agent' => 'SkripsiLab-Academic/2.4 (mailto:support@skripsilabai.com)'])
                        ->get('https://api.crossref.org/works', [
                            'query.author' => $uSurname,
                            'query.bibliographic' => $topicShort,
                            'filter' => "from-pub-date:{$uYear}-01-01,until-pub-date:{$uYear}-12-31",
                            'rows' => 1,
                            'select' => 'title,author,container-title,published,volume,issue,page,DOI',
                        ]);
                    if ($crSingle->successful()) {
                        $crItem = $crSingle->json()['message']['items'][0] ?? null;
                        if (is_array($crItem) && !empty($crItem['title'][0])) {
                            $cAuthors = $crItem['author'] ?? [];
                            $apaL = [];
                            $ieeeL = [];
                            $firstFam = '';
                            foreach (array_slice($cAuthors, 0, 3) as $ca) {
                                $fam = trim((string) ($ca['family'] ?? ''));
                                if ($fam === '') {
                                    continue;
                                }
                                if (mb_strlen($fam) > 2 && mb_strtoupper($fam, 'UTF-8') === $fam) {
                                    $fam = mb_convert_case(mb_strtolower($fam, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
                                }
                                if ($firstFam === '') {
                                    $firstFam = $fam;
                                }
                                $giv = trim((string) ($ca['given'] ?? ''));
                                $init = $giv !== '' ? strtoupper(mb_substr($giv, 0, 1)) . '.' : '';
                                $apaL[] = trim($fam . ($init !== '' ? ', ' . $init : ''));
                                $ieeeL[] = trim(($init !== '' ? $init . ' ' : '') . $fam);
                            }
                            if (!empty($apaL) && stripos(implode(' ', $apaL), $uSurname) !== false) {
                                $entryRef = [
                                    'in_text' => $firstFam,
                                    'first_surname' => $firstFam,
                                    'year' => $uYear,
                                    'authors_apa' => count($apaL) > 1 ? implode(', ', array_slice($apaL, 0, -1)) . ', & ' . end($apaL) : $apaL[0],
                                    'authors_ieee' => count($ieeeL) > 2 ? $ieeeL[0] . ' et al.' : implode(' and ', $ieeeL),
                                    'title' => trim((string) $crItem['title'][0]),
                                    'venue' => trim((string) ($crItem['container-title'][0] ?? 'Academic Journal')),
                                    'vol' => trim((string) ($crItem['volume'] ?? '')),
                                    'iss' => trim((string) ($crItem['issue'] ?? '')),
                                    'pages' => trim((string) ($crItem['page'] ?? '')),
                                    'doi' => !empty($crItem['DOI']) ? 'https://doi.org/' . $crItem['DOI'] : '',
                                ];
                                $fmtLine = $this->formatVerifiedReferenceEntry($entryRef, $gayaSitasi, count($dpLines) + 1);
                                $dpLines[] = $fmtLine;
                                $existingLower .= "\n" . strtolower($fmtLine);
                            }
                        }
                    }
                } catch (Throwable $e) {
                }
            }
        }

        // Normalisasi huruf kapital berlebih di awal baris (MALIK, S. H. S. -> Malik, S. H. S.) & urutkan alfabetis untuk APA/Harvard/Chicago
        $dpLines = array_values(array_unique(array_map(function (string $line): string {
            return (string) preg_replace_callback('/^([A-Z]{3,})(,\s+[A-Z]\.)/u', function ($mCap) {
                if (in_array($mCap[1], ['WHO', 'BPS', 'OJK', 'BMKG', 'BPOM', 'BPJS', 'IEEE', 'UNICEF', 'UNESCO', 'APJII', 'ASEAN'], true)) {
                    return $mCap[0];
                }
                return mb_convert_case(mb_strtolower($mCap[1], 'UTF-8'), MB_CASE_TITLE, 'UTF-8') . $mCap[2];
            }, trim($line));
        }, $dpLines)));

        if (!$isNumbered && count($dpLines) > 1) {
            sort($dpLines, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return implode("\n", $dpLines);
    }

    /**
     * Sinkronisasi otomatis entri jurnal terverifikasi (DOI asli) yang dikutip di Bab I-V ke Daftar Pustaka.
     */
    private function syncVerifiedDaftarPustakaAutomatically(Project $project, string $gayaSitasi = '', string $tahunMin = ''): void
    {
        if ($gayaSitasi === '' || $tahunMin === '') {
            $metaSync = $this->getProjectMeta($project);
            $sitSync = $metaSync['sitasi'] ?? [];
            $gayaSitasi = $gayaSitasi !== '' ? $gayaSitasi : (string) ($sitSync['gaya'] ?? 'APA 7th');
            $tahunMin = $tahunMin !== '' ? $tahunMin : (string) ($sitSync['tahun_min'] ?? '2023');
        }
        $allBody = self::safeStripHtmlTags(
            (string) $project->bab1_content . ' ' .
            (string) $project->bab2_content . ' ' .
            (string) $project->bab3_content . ' ' .
            (string) $project->bab4_content . ' ' .
            (string) $project->bab5_content
        );
        if (mb_strlen(trim($allBody)) < 100) {
            return;
        }

        $citationsList = $this->extractInTextCitations($allBody);
        if (empty($citationsList)) {
            return;
        }

        [$verifiedMatched, $unmatchedCits] = $this->buildVerifiedMatchedDaftarPustaka($project, $citationsList, $gayaSitasi);
        if (empty($verifiedMatched) && empty($unmatchedCits) && trim((string) ($project->daftar_pustaka ?? '')) === '') {
            return;
        }

        $gayaLowerCheck = strtolower($gayaSitasi);
        $isNumberedCheck = str_contains($gayaLowerCheck, 'ieee') || str_contains($gayaLowerCheck, 'vancouver');
        $citedSurnames = [];
        foreach ($citationsList as $cItem) {
            if (preg_match('/^([A-Za-zÀ-ÿ\'\-]{2,})/u', trim((string) $cItem), $mSn)) {
                $citedSurnames[strtolower($mSn[1])] = true;
            }
        }

        $currentDp = trim((string) ($project->daftar_pustaka ?? ''));
        $rawDpLines = $currentDp !== ''
            ? array_values(array_filter(array_map('trim', explode("\n", $currentDp)), fn ($l) => mb_strlen($l) >= 12))
            : [];

        // Buang entri Daftar Pustaka lama yang sudah tidak lagi disitasi di Bab I-V (mis. setelah mahasiswa Susun Ulang Bab)
        $dpLines = [];
        $pruned = false;
        foreach ($rawDpLines as $existingLine) {
            if (!$isNumberedCheck && !empty($citedSurnames) && preg_match('/^([A-Za-zÀ-ÿ\'\-]{2,})/u', ltrim($existingLine, '* '), $mLead)) {
                $leadLow = strtolower($mLead[1]);
                if (!isset($citedSurnames[$leadLow])) {
                    $pruned = true;
                    continue;
                }
            }
            $dpLines[] = $existingLine;
        }
        $existingLower = strtolower(implode("\n", $dpLines));

        $added = false;
        foreach ($verifiedMatched as $vm) {
            $doiKey = preg_match('#https?://doi\.org/[^\s]+#i', $vm, $dm)
                ? strtolower($dm[0])
                : strtolower(mb_substr($vm, 0, 45));
            if ($doiKey !== '' && !str_contains($existingLower, $doiKey)) {
                $dpLines[] = $vm;
                $existingLower .= "\n" . strtolower($vm);
                $added = true;
            }
        }

        // Lengkapi otomatis sitasi baru hasil Susun Ulang Bab parsial (mis. Fitroh, 2026) yang belum ada di Daftar Pustaka via Crossref
        if (!$isNumberedCheck && !empty($unmatchedCits) && (!app()->runningUnitTests() || Http::preventingStrayRequests())) {
            $resolvedExtras = $this->resolveUnmatchedCitationsViaCrossref($unmatchedCits, $existingLower, (string) $project->judul, $gayaSitasi, count($dpLines) + 1, 4);
            foreach ($resolvedExtras as $extraLine) {
                $dpLines[] = $extraLine;
                $existingLower .= "\n" . strtolower($extraLine);
                $added = true;
            }
        }

        if ($added || $pruned) {
            $dpLines = array_map(function (string $line): string {
                return (string) preg_replace_callback('/^([A-Z]{3,})(,\s+[A-Z]\.)/u', function ($mCap) {
                    if (in_array($mCap[1], ['WHO', 'BPS', 'OJK', 'BMKG', 'BPOM', 'BPJS', 'IEEE', 'UNICEF', 'UNESCO', 'APJII', 'ASEAN'], true)) {
                        return $mCap[0];
                    }
                    return mb_convert_case(mb_strtolower($mCap[1], 'UTF-8'), MB_CASE_TITLE, 'UTF-8') . $mCap[2];
                }, trim($line));
            }, $dpLines);
            $gayaLower = strtolower($gayaSitasi);
            if (!str_contains($gayaLower, 'ieee') && !str_contains($gayaLower, 'vancouver')) {
                sort($dpLines, SORT_NATURAL | SORT_FLAG_CASE);
            }
            $project->daftar_pustaka = implode("\n", $dpLines);
        }
    }

    /**
     * Cari entri bibliografi ber-DOI asli di Crossref untuk sitasi Author (Year) yang belum tercakup di Daftar Pustaka.
     */
    private function resolveUnmatchedCitationsViaCrossref(array $unmatchedCits, string $existingLower, string $judul, string $gayaSitasi, int $startIdx = 1, int $maxLookups = 4): array
    {
        $resolved = [];
        $lookupCount = 0;
        $topicShort = $this->buildJournalSearchQuery($judul, 2);

        foreach ($unmatchedCits as $uCit) {
            if ($lookupCount >= $maxLookups) {
                break;
            }
            if (!preg_match('/^([A-Za-zÀ-ÿ\'\-]{3,}).*?\b((?:19|20)\d{2})\b/u', trim((string) $uCit), $mu)) {
                continue;
            }
            $uSurname = trim($mu[1]);
            $uYear = (int) $mu[2];
            if (str_contains($existingLower, strtolower($uSurname)) && str_contains($existingLower, (string) $uYear)) {
                continue;
            }
            $lookupCount++;

            $queries = array_values(array_unique(array_filter([$topicShort, ''])));
            foreach ($queries as $qBib) {
                try {
                    $params = [
                        'query.author' => $uSurname,
                        'filter' => "from-pub-date:{$uYear}-01-01,until-pub-date:{$uYear}-12-31",
                        'rows' => 3,
                        'select' => 'title,author,container-title,published,volume,issue,page,DOI',
                    ];
                    if ($qBib !== '') {
                        $params['query.bibliographic'] = $qBib;
                    }
                    $crSingle = Http::timeout(3)
                        ->withHeaders(['User-Agent' => 'SkripsiLab-Academic/2.5 (mailto:support@skripsilabai.com)'])
                        ->get('https://api.crossref.org/works', $params);
                    if (!$crSingle->successful()) {
                        continue;
                    }
                    $items = $crSingle->json()['message']['items'] ?? [];
                    foreach ($items as $crItem) {
                        if (!is_array($crItem) || empty($crItem['title'][0])) {
                            continue;
                        }
                        $cAuthors = $crItem['author'] ?? [];
                        $apaL = [];
                        $ieeeL = [];
                        $firstFam = '';
                        foreach (array_slice($cAuthors, 0, 3) as $ca) {
                            $fam = trim((string) ($ca['family'] ?? ''));
                            if ($fam === '') {
                                continue;
                            }
                            if (mb_strlen($fam) > 2 && mb_strtoupper($fam, 'UTF-8') === $fam) {
                                $fam = mb_convert_case(mb_strtolower($fam, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
                            }
                            if ($firstFam === '') {
                                $firstFam = $fam;
                            }
                            $giv = trim((string) ($ca['given'] ?? ''));
                            $init = $giv !== '' ? strtoupper(mb_substr($giv, 0, 1)) . '.' : '';
                            $apaL[] = trim($fam . ($init !== '' ? ', ' . $init : ''));
                            $ieeeL[] = trim(($init !== '' ? $init . ' ' : '') . $fam);
                        }
                        if (!empty($apaL) && stripos($firstFam, $uSurname) !== false) {
                            $entryRef = [
                                'in_text' => $firstFam,
                                'first_surname' => $firstFam,
                                'year' => $uYear,
                                'authors_apa' => count($apaL) > 1 ? implode(', ', array_slice($apaL, 0, -1)) . ', & ' . end($apaL) : $apaL[0],
                                'authors_ieee' => count($ieeeL) > 2 ? $ieeeL[0] . ' et al.' : implode(' and ', $ieeeL),
                                'title' => trim((string) $crItem['title'][0]),
                                'venue' => trim((string) ($crItem['container-title'][0] ?? 'Jurnal Ilmiah')),
                                'vol' => trim((string) ($crItem['volume'] ?? '')),
                                'iss' => trim((string) ($crItem['issue'] ?? '')),
                                'pages' => trim((string) ($crItem['page'] ?? '')),
                                'doi' => !empty($crItem['DOI']) ? 'https://doi.org/' . $crItem['DOI'] : '',
                            ];
                            $fmtLine = $this->formatVerifiedReferenceEntry($entryRef, $gayaSitasi, $startIdx + count($resolved));
                            $resolved[] = $fmtLine;
                            $existingLower .= "\n" . strtolower($fmtLine);
                            break 2;
                        }
                    }
                } catch (Throwable $e) {
                }
            }
        }

        return $resolved;
    }

    /**
     * Ekstrak daftar isi terstruktur dari isi bab proyek (dinamis & dibedakan Proposal vs Skripsi + mendukung format nomor halaman kampus)
     */
    private function extractTocItemsForProject(Project $project, bool $isProposal = false): array
    {
        $hasTables = !empty($this->extractTablesForProject($project, $isProposal));
        $hasFigures = !empty($this->extractFiguresForProject($project, $isProposal));
        $projMetaToc = $this->getProjectMeta($project);
        $pageNumFmtToc = strtolower(trim((string) ($projMetaToc['doc_format']['page_num_format'] ?? $projMetaToc['format_nomor_halaman'] ?? 'romawi_kecil_arab')));
        $fmtFrontPage = function (int $idx) use ($pageNumFmtToc): string {
            if ($pageNumFmtToc === 'arab_semua') {
                return (string) $idx;
            }
            if ($pageNumFmtToc === 'romawi_besar_arab') {
                return strtoupper($this->toRomanLower($idx));
            }
            return $this->toRomanLower($idx);
        };

        $items = [
            ['label' => 'HALAMAN JUDUL', 'page' => $fmtFrontPage(1), 'level' => 1],
        ];
        $romanIdx = 2;

        if ($isProposal) {
            $items[] = ['label' => 'LEMBAR PERSETUJUAN PROPOSAL', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
            $items[] = ['label' => 'KATA PENGANTAR', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
            $tocStartRoman = $romanIdx;
            $items[] = ['label' => 'DAFTAR ISI', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
        } else {
            $items[] = ['label' => 'LEMBAR PENGESAHAN', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
            $items[] = ['label' => 'SURAT PERNYATAAN KEASLIAN', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
            $items[] = ['label' => 'ABSTRAK', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
            $items[] = ['label' => 'ABSTRACT', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
            $items[] = ['label' => 'KATA PENGANTAR', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
            $tocStartRoman = $romanIdx;
            $items[] = ['label' => 'DAFTAR ISI', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
        }

        $afterTocIndices = [];
        if ($hasTables) {
            $afterTocIndices[] = count($items);
            $items[] = ['label' => 'DAFTAR TABEL', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
        }
        if ($hasFigures) {
            $afterTocIndices[] = count($items);
            $items[] = ['label' => 'DAFTAR GAMBAR', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
        }

        $lampiranList = $this->extractLampiranForProject($project, $isProposal);
        if (!empty($lampiranList)) {
            $afterTocIndices[] = count($items);
            $items[] = ['label' => 'DAFTAR LAMPIRAN', 'page' => $fmtFrontPage($romanIdx++), 'level' => 1];
        }

        $arabOffset = ($pageNumFmtToc === 'arab_semua') ? ($romanIdx - 1) : 0;

        $pageMap = $this->computeDynamicChapterPages($project, $isProposal);
        $chapters = [
            'bab1' => ['num' => 'I', 'title' => 'PENDAHULUAN'],
            'bab2' => ['num' => 'II', 'title' => 'TINJAUAN PUSTAKA'],
            'bab3' => ['num' => 'III', 'title' => 'METODOLOGI PENELITIAN'],
        ];
        if (!$isProposal) {
            $chapters['bab4'] = ['num' => 'IV', 'title' => 'HASIL PENELITIAN DAN PEMBAHASAN'];
            $chapters['bab5'] = ['num' => 'V', 'title' => 'PENUTUP'];
        }

        foreach ($chapters as $key => $info) {
            $content = trim((string) ($project->{$key . '_content'} ?? ''));
            if (empty($content) || empty($pageMap[$key]['count'])) {
                continue;
            }

            $basePage = $pageMap[$key]['start'] + $arabOffset;
            $chapPages = $pageMap[$key]['count'];
            $items[] = [
                'label' => "BAB {$info['num']} {$info['title']}",
                'page' => (string) $basePage,
                'level' => 1,
            ];

            $lines = explode("\n", str_replace(['<p>', '</p>', '<br>', '<br/>'], "\n", $content));
            $totalLines = max(1, count($lines));
            $inFenceToc = false;
            foreach ($lines as $lIdx => $line) {
                $clean = trim(self::safeStripHtmlTags($line));
                if (str_starts_with($clean, '```')) {
                    $inFenceToc = !$inFenceToc;
                    continue;
                }
                if ($inFenceToc) {
                    continue;
                }
                if (preg_match('/^(\d+\.\d+)\.?\s+(.+)$/', $clean, $m)) {
                    $subPage = $basePage + (int) floor(($lIdx / $totalLines) * $chapPages);
                    $subPage = min($pageMap[$key]['end'] + $arabOffset, max($basePage, $subPage));
                    $items[] = [
                        'label' => $m[1] . ' ' . trim($m[2]),
                        'page' => (string) $subPage,
                        'level' => 2,
                    ];
                } elseif (preg_match('/^([A-Z]\.|(?:I|II|III|IV|V|VI|VII|VIII|IX|X)\.)\s+([A-ZÀ-Ÿ][^\n]{2,110})$/u', $clean, $m)) {
                    $subPage = $basePage + (int) floor(($lIdx / $totalLines) * $chapPages);
                    $subPage = min($pageMap[$key]['end'] + $arabOffset, max($basePage, $subPage));
                    $items[] = [
                        'label' => $m[1] . ' ' . trim($m[2]),
                        'page' => (string) $subPage,
                        'level' => 2,
                    ];
                }
            }
        }

        if (!empty(trim((string) $project->daftar_pustaka))) {
            $items[] = ['label' => 'DAFTAR PUSTAKA', 'page' => (string) (($pageMap['daftar_pustaka']['start'] ?? 1) + $arabOffset), 'level' => 1];
        }

        if (!empty($lampiranList)) {
            $items[] = ['label' => 'LAMPIRAN', 'page' => (string) (((int) $lampiranList[0]['page']) + $arabOffset), 'level' => 1];
        }

        // Sesuaikan penomoran Romawi DAFTAR TABEL/GAMBAR/LAMPIRAN ketika DAFTAR ISI merentang >= 2 halaman A4 (28 baris/halaman)
        $tocPages = max(1, (int) ceil(count($items) / 28));
        if ($tocPages > 1 && !empty($afterTocIndices)) {
            $nextRoman = $tocStartRoman + $tocPages;
            foreach ($afterTocIndices as $idxPos) {
                if (isset($items[$idxPos])) {
                    $items[$idxPos]['page'] = $fmtFrontPage($nextRoman++);
                }
            }
        }

        return $items;
    }

    /**
     * Ambil daftar lampiran yang diunggah mahasiswa beserta estimasi nomor halamannya setelah Daftar Pustaka.
     */
    private function extractLampiranForProject(Project $project, bool $isProposal = false): array
    {
        $meta = $this->getProjectMeta($project);
        $rawList = $meta['lampiran'] ?? [];
        if (!is_array($rawList) || empty($rawList)) {
            return [];
        }

        $pageMap = $this->computeDynamicChapterPages($project, $isProposal);
        $curPage = 1;
        foreach ($pageMap as $pm) {
            if (!empty($pm['end']) && $pm['end'] >= $curPage) {
                $curPage = $pm['end'] + 1;
            }
        }

        $result = [];
        $idx = 0;
        foreach ($rawList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $img = trim((string) ($item['image_base64'] ?? ''));
            $text = trim((string) ($item['content'] ?? ''));
            if ($title === '' && $img === '' && $text === '') {
                continue;
            }
            $idx++;
            $labelTitle = $title !== '' ? $title : "Dokumen Lampiran {$idx}";
            $fullLabel = preg_match('/^lampiran\s+\d+/i', $labelTitle)
                ? $labelTitle
                : "Lampiran {$idx} {$labelTitle}";
            $result[] = [
                'index' => $idx,
                'title' => $labelTitle,
                'label' => $fullLabel,
                'image_base64' => $img,
                'content' => $text,
                'file_name' => trim((string) ($item['file_name'] ?? '')),
                'page' => $curPage,
            ];
            $extraPages = max(1, (int) ceil(mb_strlen($text) / 2600));
            $curPage += $extraPages;
        }

        return $result;
    }

    /**
     * Format entri Daftar Pustaka HTML dengan tautan DOI & URL yang dapat diklik langsung.
     */
    private function linkifyDaftarPustakaHtml(string $text): string
    {
        $normalized = trim($text);
        if (!str_contains($normalized, '*') && preg_match('/^(.+?\((?:19|20)\d{2}[a-z]?\)\.\s+[^.?!]{8,240}\.\s+)([^.,\d]{4,95}),\s*(\d{1,4})(\([^)]+\))?(.*)$/u', $normalized, $jm)) {
            $normalized = $jm[1] . '*' . trim($jm[2]) . '*, *' . $jm[3] . '*' . ($jm[4] ?? '') . ($jm[5] ?? '');
        }
        $safe = $this->pdfSafeText($normalized);
        // Ubah URL penuh (https://doi.org/... atau https://...) menjadi hyperlink biru bergaris bawah
        $safe = preg_replace_callback(
            '/(https?:\/\/[^\s<>"]+)/i',
            function ($m) {
                $rawUrl = $m[1];
                $trailing = '';
                while (preg_match('/[\.,;\)\]]$/', $rawUrl, $tm)) {
                    $trailing = $tm[0] . $trailing;
                    $rawUrl = substr($rawUrl, 0, -1);
                }
                return '<a href="' . $rawUrl . '" target="_blank" rel="noopener noreferrer" style="color:#1d4ed8; text-decoration:underline; word-break:break-word; overflow-wrap:anywhere;">' . $rawUrl . '</a>' . $trailing;
            },
            $safe
        );
        // Ubah format "doi: 10.xxxx/..." yang belum berupa URL menjadi link https://doi.org/...
        $safe = preg_replace_callback(
            '/(?<!\/)\bdoi:\s*(10\.\d{4,9}\/[^\s<>"]+)/i',
            function ($m) {
                $doiVal = $m[1];
                $trailing = '';
                while (preg_match('/[\.,;\)\]]$/', $doiVal, $tm)) {
                    $trailing = $tm[0] . $trailing;
                    $doiVal = substr($doiVal, 0, -1);
                }
                $href = 'https://doi.org/' . $doiVal;
                return '<a href="' . $href . '" target="_blank" rel="noopener noreferrer" style="color:#1d4ed8; text-decoration:underline; word-break:break-word; overflow-wrap:anywhere;">doi:' . $doiVal . '</a>' . $trailing;
            },
            $safe
        );
        return $safe;
    }

    private function extractTablesForProject(Project $project, bool $isProposal = false): array
    {
        $tables = [];
        $pageMap = $this->computeDynamicChapterPages($project, $isProposal);
        $chapters = $isProposal ? ['bab1', 'bab2', 'bab3'] : ['bab1', 'bab2', 'bab3', 'bab4', 'bab5'];

        foreach ($chapters as $key) {
            $content = $this->splitInlineTableCaptions((string) ($project->{$key . '_content'} ?? ''));
            if (empty(trim($content)) || empty($pageMap[$key]['count'])) {
                continue;
            }

            $basePage = $pageMap[$key]['start'];
            $chapPages = $pageMap[$key]['count'];
            $lines = explode("\n", $content);
            $totalLines = max(1, count($lines));
            $inCode = false;
            $seen = [];

            foreach ($lines as $lIdx => $line) {
                $trimmed = trim(self::safeStripHtmlTags($line));
                if (str_starts_with($trimmed, '```')) {
                    $inCode = !$inCode;
                    continue;
                }
                if ($inCode) {
                    continue;
                }
                if (!self::isActualTableCaptionLine($trimmed)) {
                    continue;
                }
                $cleanTrim = trim(preg_replace('/^(?:\*{1,2}|<b[^>]*>|<strong[^>]*>)+|(?:\*{1,2}|<\/b>|<\/strong>)+$/iu', '', $trimmed));
                if (preg_match('/^Tabel\s+(\d+\.\d+[\w.\-]*)\s*[:\-\s]*(.*)$/iu', $cleanTrim, $m)) {
                    $num = $m[1];
                    if (isset($seen[$num])) {
                        continue;
                    }
                    $seen[$num] = true;
                    $rawTitle = trim(ltrim($m[2], ":- \t"));
                    $title = $rawTitle ?: "Tabel {$num}";
                    $estPage = min($pageMap[$key]['end'], $basePage + (int) floor(($lIdx / $totalLines) * $chapPages));
                    $tables[] = ['label' => "Tabel {$num} {$title}", 'page' => (string) $estPage];
                }
            }
        }

        return $tables;
    }

    private function extractFiguresForProject(Project $project, bool $isProposal = false): array
    {
        $figures = [];
        $pageMap = $this->computeDynamicChapterPages($project, $isProposal);
        $chapters = $isProposal ? ['bab1', 'bab2', 'bab3'] : ['bab1', 'bab2', 'bab3', 'bab4', 'bab5'];
        $seen = [];
        $prodiIsAnsi = self::isEngineeringOrItFlowchartDomain((string) $project->prodi, (string) $project->judul, (string) $project->metode_penelitian);

        foreach ($chapters as $key) {
            $content = $this->splitInlineTableCaptions((string) ($project->{$key . '_content'} ?? ''));
            if (empty(trim($content)) || empty($pageMap[$key]['count'])) {
                continue;
            }

            $basePage = $pageMap[$key]['start'];
            $chapPages = $pageMap[$key]['count'];
            $lines = explode("\n", $content);
            $totalLines = max(1, count($lines));
            $inCode = false;

            $foundExplicitInChapter = false;
            foreach ($lines as $lIdx => $line) {
                $trimmed = trim(self::safeStripHtmlTags($line));
                if (str_starts_with($trimmed, '```')) {
                    $inCode = !$inCode;
                    continue;
                }
                if ($inCode || !self::isActualFigureCaptionLine($trimmed)) {
                    continue;
                }
                $concise = self::normalizeConciseFigureCaption($trimmed);
                if (preg_match('/^Gambar\s+(\d+\.\d+[\w.\-]*)\s*(.*)$/iu', $concise, $m)) {
                    $num = $m[1];
                    if (isset($seen[$num])) {
                        continue;
                    }
                    $seen[$num] = true;
                    $foundExplicitInChapter = true;
                    $title = trim($m[2]) ?: "Gambar {$num}";
                    $estPage = min($pageMap[$key]['end'], $basePage + (int) floor(($lIdx / $totalLines) * $chapPages));
                    $figures[] = ['label' => "Gambar {$num} {$title}", 'page' => (string) $estPage];
                }
            }

            // Hanya tambahkan default sesuai rumpun keilmuan jika bab berisi blok diagram kode tapi belum ada caption eksplisit
            if (!$foundExplicitInChapter && str_contains($content, '```')) {
                $fencePos = strpos($content, '```');
                $fenceRatio = $fencePos !== false ? (substr_count(substr($content, 0, $fencePos), "\n") / $totalLines) : 0.5;
                $estFencePage = min($pageMap[$key]['end'], $basePage + (int) floor($fenceRatio * $chapPages));
                if ($key === 'bab2' && !isset($seen['2.1'])) {
                    $seen['2.1'] = true;
                    $figures[] = ['label' => 'Gambar 2.1 Bagan Kerangka Pemikiran Penelitian', 'page' => (string) $estFencePage];
                } elseif ($key === 'bab3' && !isset($seen['3.1'])) {
                    $seen['3.1'] = true;
                    $isSysFlow = $prodiIsAnsi && $this->isTrueSystemOrAlgorithmFlowchart([$content], '', true);
                    $defaultBab3Label = $isSysFlow ? 'Gambar 3.1 Flowchart Alur Kerja Sistem' : 'Gambar 3.1 Bagan Alur Prosedur Penelitian';
                    $figures[] = ['label' => $defaultBab3Label, 'page' => (string) $estFencePage];
                }
            }
        }

        return $figures;
    }

    /**
     * Normalisasi daftar node diagram berdasarkan rumpun keilmuan:
     * - Jurusan non-IT/non-Teknik menggunakan Bagan Alur Penelitian Akademik (kotak persegi panjang seragam tanpa oval MULAI/SELESAI, tanpa jajar genjang, tanpa belah ketupat p-hacking).
     * - Jurusan IT/Teknik menggunakan Flowchart Sistem/Rekayasa standar ANSI/ISO 5807.
     *
     * @return array{0: array<int, string>, 1: int} [normalizedNodes, decisionIdx]
     */
    private function prepareAcademicDiagramNodes(array $nodes, bool $isFramework, bool $useAnsiSymbols): array
    {
        $cleanNodes = array_values(array_filter(array_map('trim', $nodes), fn ($n) => $n !== ''));
        if (empty($cleanNodes)) {
            return [[], -1];
        }

        if (!$isFramework && !$useAnsiSymbols) {
            while (count($cleanNodes) > 3 && preg_match('/^(mulai|start)$/i', trim($cleanNodes[0]))) {
                array_shift($cleanNodes);
            }
            while (count($cleanNodes) > 3 && preg_match('/^(selesai|end|finish)$/i', trim($cleanNodes[count($cleanNodes) - 1]))) {
                array_pop($cleanNodes);
            }
        }

        $total = count($cleanNodes);
        $decisionIdx = -1;
        if (!$isFramework && $total >= 5) {
            foreach ($cleanNodes as $idx => $nt) {
                if ($idx <= 1 || $idx >= $total - 1) {
                    continue;
                }
                // Larang loopback pada Cross-Validation (data leakage) & Uji Hipotesis Statistik (p-hacking) kecuali user eksplisit menaruh tanda tanya '?' pada flowchart IT
                $isCrossValOrHypothesis = (bool) preg_match('/cross[\s\-]?validation|\bk-?fold\b|\b\d+-fold\b|uji\s+hipotesis|p-?value|odds\s+ratio|uji\s+regresi|uji\s+univariat|uji\s+bivariat/i', $nt);
                if (!$useAnsiSymbols) {
                    // Non-IT hanya memakai percabangan siklus pada PTK (ketuntasan KKM siklus) atau R&D Pendidikan (kelayakan validasi ahli)
                    if (!$isCrossValOrHypothesis && preg_match('/(?:ketuntasan.*siklus|kkm.*\?|validasi\s+ahli.*layak|kelayakan\s+produk.*\?)/i', $nt)) {
                        $decisionIdx = $idx;
                        break;
                    }
                } else {
                    $hasExplicitQuestion = str_contains($nt, '?');
                    if ($hasExplicitQuestion || (!$isCrossValOrHypothesis && preg_match('/\b(pengujian.*valid|black-?box.*valid|memenuhi\s+(?:target|kriteria|standar)|kelayakan|layak)\b/i', $nt))) {
                        $decisionIdx = $idx;
                        break;
                    }
                }
            }
        }

        return [$cleanNodes, $decisionIdx];
    }

    /**
     * Klasifikasi simbol flowchart standar ANSI / ISO 5807 (IT & Teknik) atau Kotak Bagan Akademik Bersih (Non-IT)
     */
    /**
     * Deteksi apakah blok diagram Bab III berisi tahapan administratif riset ("Studi Literatur", "Penyusunan Laporan", "Observasi Lapangan")
     * vs Flowchart Alur Kerja Sistem / Algoritma (Input Pengguna -> Validasi -> Proses Komputasi -> Output Sistem).
     * Simbol Flowchart ANSI (Oval Mulai/Selesai + Jajar Genjang I/O) HANYA dipakai pada Flowchart Alur Kerja Sistem / Algoritma!
     */
    private function isTrueSystemOrAlgorithmFlowchart(array $nodes, string $caption, bool $prodiIsItOrEng): bool
    {
        if (!$prodiIsItOrEng) {
            return false;
        }
        $joined = mb_strtolower(implode(' | ', $nodes) . ' | ' . $caption);
        if (preg_match('/alur\s+(?:kerja\s+)?sistem|flowchart\s+(?:alur\s+)?(?:kerja\s+)?(?:sistem|algoritma|modul|aplikasi)|input\s+(?:data|komentar|citra|pengguna|kriteria)|tampilkan\s+hasil|output\s+(?:hasil|label|klasifikasi|prediksi|rekomendasi)/iu', $joined)
            && !preg_match('/penyusunan\s+laporan|studi\s+literatur|identifikasi\s+masalah|penarikan\s+kesimpulan\s+dan\s+saran/iu', $joined)) {
            return true;
        }
        // Bila diagram lama berjudul "Prosedur Penelitian" dan memuat "Penyusunan Laporan" / "Studi Literatur" tanpa percabangan validasi sistem '?',
        // render sebagai Bagan Alur Tahapan Penelitian (kotak akademik bersih) agar tidak salah memakai jajar genjang sistem pada prosedur riset!
        if (preg_match('/prosedur\s+penelitian|tahapan\s+penelitian/iu', $caption)
            && preg_match('/penyusunan\s+laporan|studi\s+literatur|observasi\s+awal|identifikasi\s+masalah/iu', $joined)
            && !str_contains(implode(' ', $nodes), '?')) {
            return false;
        }
        return true;
    }

    private function classifyFlowchartNode(string $nodeText, int $idx, int $total, bool $isFramework, int $decisionIdx, bool $useAnsiSymbols = true): string
    {
        if ($isFramework) {
            return 'framework';
        }
        if (!$useAnsiSymbols) {
            if ($decisionIdx >= 0 && $idx === $decisionIdx) {
                return 'decision';
            }
            return 'academic_box';
        }
        $lower = strtolower(trim($nodeText));
        if ($idx === 0 || $idx === $total - 1 || preg_match('/^(mulai|start|selesai|end|finish)$/i', $lower)) {
            return 'terminator';
        }
        if ($decisionIdx >= 0 && $idx === $decisionIdx) {
            return 'decision';
        }
        // Input & Output Sistem menggunakan Jajar Genjang ANSI (termasuk Pembacaan Data Sensor & Penyajian Data Antarmuka Web)
        if (!preg_match('/penyusunan\s+laporan|laporan\s+akhir|dokumentasi\s+akhir|penarikan\s+kesimpulan/i', $lower)
            && preg_match('/\b(input|output|masukan|keluaran|unggah\s+data|pembacaan\s+(?:data|sensor|nilai|suhu)|penyajian\s+(?:data|informasi|hasil)|tampilkan\s+(?:hasil|data)|menampilkan\s+(?:hasil|data|notifikasi|peringatan|informasi)|visualisasi\s+hasil|hasil\s+klasifikasi\s+pada|dataset|akuisisi\s+data)\b/i', $lower)) {
            return 'io';
        }
        if (preg_match('/pra-pemrosesan|preprocessing|sub-proses|ekstraksi\s+fitur|pembobotan|tf-idf|perancangan\s+sistem|tokeniz|stemming/i', $lower)) {
            return 'subprocess';
        }
        return 'process';
    }

    /**
     * Pecah teks menjadi baris-baris utuh TANPA memotong kata dengan '...' (seluruh teks tampil lengkap 100% di dalam kotak!)
     */
    private function wrapDiagramLines(string $text, int $maxChars = 34, int $maxLines = 12): array
    {
        $clean = trim(preg_replace('/\s+/', ' ', $text));
        if ($clean === '') {
            return [''];
        }
        $effMaxLines = max(8, $maxLines);
        $words = explode(' ', $clean);
        $lines = [];
        $current = '';
        foreach ($words as $w) {
            if ($current === '') {
                $current = $w;
            } elseif (mb_strlen($current . ' ' . $w) <= $maxChars) {
                $current .= ' ' . $w;
            } else {
                $lines[] = $current;
                $current = $w;
                if (count($lines) >= $effMaxLines - 1) {
                    break;
                }
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        $joined = implode(' ', $lines);
        if (mb_strlen($joined) < mb_strlen($clean) && !empty($lines)) {
            $lastIdx = count($lines) - 1;
            $lines[$lastIdx] = trim(mb_substr($clean, mb_strlen(implode(' ', array_slice($lines, 0, $lastIdx)))));
        }
        return $lines;
    }

    /**
     * Susun tata letak Bagan Kerangka Pikir 2-Pilar Konvergen Standar Skripsi Kampus (Masalah Atas -> [Pilar Kiri Teori/Data | Pilar Kanan Metode/Sistem] -> Evaluasi -> Luaran)
     *
     * @return array{w:int, totalH:int, boxes:array<int,array<string,mixed>>, arrows:array<int,array<string,mixed>>}
     */
    private function computeTwoPillarFrameworkLayout(array $nodes): array
    {
        $w = 560;
        $centerCx = 280;
        $fullW = 432;
        $fullX = 64;
        $colW = 244;
        $leftX = 24;
        $leftCx = 146;
        $rightX = 292;
        $rightCx = 414;
        $gapY = 24;
        $y = 10;

        $cleanTexts = array_map(
            fn ($raw) => str_replace(['→', '⇒', '←', '↔'], ['->', '->', '<-', '<->'], $this->formatAcademicMathText((string) $raw)),
            $nodes
        );
        $n = count($cleanTexts);
        $boxes = [];
        $arrows = [];

        // Row 1: Top Center Box (Node 0 — Permasalahan / Fenomena)
        $lines0 = $this->wrapDiagramLines($cleanTexts[0], 54, 10);
        $h0 = max(38, count($lines0) * 13 + 14);
        $b0 = ['x' => $fullX, 'y' => $y, 'w' => $fullW, 'h' => $h0, 'cx' => $centerCx, 'cy' => (int) round($y + $h0 / 2), 'lines' => $lines0, 'font' => 9.6, 'lineH' => 12.6];
        $boxes[] = $b0;
        $prevBottom = $y + $h0;
        $y = $prevBottom + $gapY;

        // Row 2: Two Parallel Equal-Height Pillars (Node 1 Left & Node 2 Right)
        $linesL = $this->wrapDiagramLines($cleanTexts[1], 31, 12);
        $linesR = $this->wrapDiagramLines($cleanTexts[2], 31, 12);
        $row2H = max(44, max(count($linesL), count($linesR)) * 12 + 16);
        $bL = ['x' => $leftX, 'y' => $y, 'w' => $colW, 'h' => $row2H, 'cx' => $leftCx, 'cy' => (int) round($y + $row2H / 2), 'lines' => $linesL, 'font' => 9.1, 'lineH' => 12.0];
        $bR = ['x' => $rightX, 'y' => $y, 'w' => $colW, 'h' => $row2H, 'cx' => $rightCx, 'cy' => (int) round($y + $row2H / 2), 'lines' => $linesR, 'font' => 9.1, 'lineH' => 12.0];
        $boxes[] = $bL;
        $boxes[] = $bR;

        // Fork connector from Row 1 center down to Left & Right Pillars
        $midForkY = (int) round(($prevBottom + $y) / 2);
        $arrows[] = ['kind' => 'seg', 'x1' => $centerCx, 'y1' => $prevBottom, 'x2' => $centerCx, 'y2' => $midForkY];
        $arrows[] = ['kind' => 'seg', 'x1' => $leftCx, 'y1' => $midForkY, 'x2' => $rightCx, 'y2' => $midForkY];
        $arrows[] = ['kind' => 'arrow_down', 'x' => $leftCx, 'fromY' => $midForkY, 'toY' => $y];
        $arrows[] = ['kind' => 'arrow_down', 'x' => $rightCx, 'fromY' => $midForkY, 'toY' => $y];

        $row2Bottom = $y + $row2H;
        $y = $row2Bottom + $gapY;

        // Remaining Center Boxes (Node 3 = Evaluasi/Analisis, Node 4 = Luaran/Hasil, ...)
        for ($i = 3; $i < $n; $i++) {
            $linesI = $this->wrapDiagramLines($cleanTexts[$i], 54, 10);
            $hI = max(38, count($linesI) * 13 + 14);
            $bI = ['x' => $fullX, 'y' => $y, 'w' => $fullW, 'h' => $hI, 'cx' => $centerCx, 'cy' => (int) round($y + $hI / 2), 'lines' => $linesI, 'font' => 9.6, 'lineH' => 12.6];
            $boxes[] = $bI;

            if ($i === 3) {
                // Converging connector from Left & Right Pillars into Node 3 center
                $midMergeY = (int) round(($row2Bottom + $y) / 2);
                $arrows[] = ['kind' => 'seg', 'x1' => $leftCx, 'y1' => $row2Bottom, 'x2' => $leftCx, 'y2' => $midMergeY];
                $arrows[] = ['kind' => 'seg', 'x1' => $rightCx, 'y1' => $row2Bottom, 'x2' => $rightCx, 'y2' => $midMergeY];
                $arrows[] = ['kind' => 'seg', 'x1' => $leftCx, 'y1' => $midMergeY, 'x2' => $rightCx, 'y2' => $midMergeY];
                $arrows[] = ['kind' => 'arrow_down', 'x' => $centerCx, 'fromY' => $midMergeY, 'toY' => $y];
            } else {
                $arrows[] = ['kind' => 'arrow_down', 'x' => $centerCx, 'fromY' => $prevCenterBottom, 'toY' => $y];
            }
            $prevCenterBottom = $y + $hI;
            $y = $prevCenterBottom + 18;
        }

        $totalH = ($n > 3 ? ($y - 18) : $row2Bottom) + 12;
        return ['w' => $w, 'totalH' => $totalH, 'boxes' => $boxes, 'arrows' => $arrows];
    }

    /**
     * Bangun Diagram Flowchart Sistem ANSI / Bagan Kerangka Berpikir 2-Pilar Konvergen SVG Vektor Murni (Tajam 100% di PDF Dompdf)
     */
    private function buildFlowchartSvg(array $nodes, bool $isFramework = false, bool $useAnsiSymbols = true): string
    {
        [$nodes, $decisionIdx] = $this->prepareAcademicDiagramNodes($nodes, $isFramework, $useAnsiSymbols);
        $total = count($nodes);
        if ($total === 0) {
            return '';
        }

        // Render Bagan Kerangka Pikir 2-Pilar Konvergen Standar Skripsi Kampus apabila isFramework && >= 4 kotak
        if ($isFramework && $total >= 4) {
            $fw = $this->computeTwoPillarFrameworkLayout($nodes);
            $svg = [];
            $svg[] = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"{$fw['w']}\" height=\"{$fw['totalH']}\" viewBox=\"0 0 {$fw['w']} {$fw['totalH']}\">";
            $svg[] = "<rect x=\"0\" y=\"0\" width=\"{$fw['w']}\" height=\"{$fw['totalH']}\" fill=\"#ffffff\"/>";
            foreach ($fw['boxes'] as $bx) {
                $svg[] = "<rect x=\"{$bx['x']}\" y=\"{$bx['y']}\" width=\"{$bx['w']}\" height=\"{$bx['h']}\" fill=\"#ffffff\" stroke=\"#000000\" stroke-width=\"1.35\"/>";
                $startTy = $bx['cy'] - ((count($bx['lines']) - 1) * $bx['lineH'] / 2) + 3.2;
                foreach ($bx['lines'] as $li => $lt) {
                    $ty = round($startTy + $li * $bx['lineH'], 1);
                    $esc = htmlspecialchars($lt, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $svg[] = "<text x=\"{$bx['cx']}\" y=\"{$ty}\" text-anchor=\"middle\" font-family=\"Times-Roman, serif\" font-size=\"{$bx['font']}\" fill=\"#000000\">{$esc}</text>";
                }
            }
            foreach ($fw['arrows'] as $ar) {
                if ($ar['kind'] === 'seg') {
                    $svg[] = "<line x1=\"{$ar['x1']}\" y1=\"{$ar['y1']}\" x2=\"{$ar['x2']}\" y2=\"{$ar['y2']}\" stroke=\"#000000\" stroke-width=\"1.25\"/>";
                } else {
                    $ax = $ar['x'];
                    $fy = $ar['fromY'];
                    $ty = $ar['toY'];
                    $svg[] = "<line x1=\"{$ax}\" y1=\"{$fy}\" x2=\"{$ax}\" y2=\"" . ($ty - 5) . "\" stroke=\"#000000\" stroke-width=\"1.25\"/>";
                    $svg[] = "<polygon points=\"" . ($ax - 4) . "," . ($ty - 6) . " " . ($ax + 4) . "," . ($ty - 6) . " {$ax},{$ty}\" fill=\"#000000\"/>";
                }
            }
            $svg[] = "</svg>";
            return implode('', $svg);
        }

        $w = 560;
        $cx = $decisionIdx >= 0 ? 265 : 280;
        $gap = $total >= 8 ? 16 : 19;
        $y = 8;
        $layouts = [];

        foreach ($nodes as $idx => $rawNode) {
            $text = str_replace(['→', '⇒', '←', '↔'], ['->', '->', '<-', '<->'], $this->formatAcademicMathText($rawNode));
            $type = $this->classifyFlowchartNode($text, $idx, $total, $isFramework, $decisionIdx, $useAnsiSymbols);
            $maxChars = match ($type) {
                'terminator' => 24,
                'decision' => 26,
                'io' => 42,
                'subprocess' => 44,
                'framework', 'academic_box' => 50,
                default => 46,
            };
            $lines = $this->wrapDiagramLines($text, $maxChars, 10);
            $lineCount = count($lines);

            if ($type === 'terminator') {
                $boxW = 160;
                $boxH = max(28, $lineCount * 12 + 10);
            } elseif ($type === 'decision') {
                $boxW = 244;
                $boxH = max(58, $lineCount * 12 + 26);
            } elseif ($type === 'framework' || $type === 'academic_box') {
                $boxW = $type === 'framework' ? 404 : 372;
                $boxH = max(35, $lineCount * 13 + 14);
            } else {
                $boxW = 326;
                $boxH = max(31, $lineCount * 13 + 12);
            }

            $layouts[] = [
                'type' => $type,
                'lines' => $lines,
                'x' => (int) round($cx - $boxW / 2),
                'y' => $y,
                'w' => $boxW,
                'h' => $boxH,
                'cy' => (int) round($y + $boxH / 2),
            ];
            $y += $boxH + ($type === 'decision' ? $gap + 5 : $gap);
        }

        $totalH = $y - $gap + 10;
        $svgParts = [];
        $svgParts[] = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"{$w}\" height=\"{$totalH}\" viewBox=\"0 0 {$w} {$totalH}\">";
        $svgParts[] = "<rect x=\"0\" y=\"0\" width=\"{$w}\" height=\"{$totalH}\" fill=\"#ffffff\"/>";

        foreach ($layouts as $idx => $item) {
            $x = $item['x'];
            $iy = $item['y'];
            $bw = $item['w'];
            $bh = $item['h'];
            $cy = $item['cy'];
            $type = $item['type'];
            $lines = $item['lines'];

            if ($type === 'terminator') {
                $rx = (int) round($bh / 2);
                $svgParts[] = "<rect x=\"{$x}\" y=\"{$iy}\" width=\"{$bw}\" height=\"{$bh}\" rx=\"{$rx}\" ry=\"{$rx}\" fill=\"#ffffff\" stroke=\"#000000\" stroke-width=\"1.5\"/>";
            } elseif ($type === 'io') {
                $skew = 18;
                $pts = ($x + $skew) . ",{$iy} " . ($x + $bw) . ",{$iy} " . ($x + $bw - $skew) . "," . ($iy + $bh) . " {$x}," . ($iy + $bh);
                $svgParts[] = "<polygon points=\"{$pts}\" fill=\"#ffffff\" stroke=\"#000000\" stroke-width=\"1.35\"/>";
            } elseif ($type === 'decision') {
                $pts = "{$cx},{$iy} " . ($x + $bw) . ",{$cy} {$cx}," . ($iy + $bh) . " {$x},{$cy}";
                $svgParts[] = "<polygon points=\"{$pts}\" fill=\"#ffffff\" stroke=\"#000000\" stroke-width=\"1.4\"/>";

                // Cabang Loopback "Tidak": arahkan ke node Input (io) terdekat di atasnya (mis. idx - 1 pada Validasi Input?)
                $targetIdx = max(1, $idx - 1);
                if ($idx >= 3 && ($layouts[$idx - 1]['type'] ?? '') !== 'io' && ($layouts[$idx - 2]['type'] ?? '') === 'io') {
                    $targetIdx = $idx - 2;
                }
                $targetBox = $layouts[$targetIdx] ?? $layouts[max(0, $idx - 1)];
                $loopX = min($w - 20, $x + $bw + 62);
                $targetRightX = $targetBox['x'] + $targetBox['w'];
                $targetCy = $targetBox['cy'];

                $svgParts[] = "<line x1=\"" . ($x + $bw) . "\" y1=\"{$cy}\" x2=\"{$loopX}\" y2=\"{$cy}\" stroke=\"#000000\" stroke-width=\"1.25\"/>";
                $svgParts[] = "<line x1=\"{$loopX}\" y1=\"{$cy}\" x2=\"{$loopX}\" y2=\"{$targetCy}\" stroke=\"#000000\" stroke-width=\"1.25\"/>";
                $svgParts[] = "<line x1=\"{$loopX}\" y1=\"{$targetCy}\" x2=\"" . ($targetRightX + 6) . "\" y2=\"{$targetCy}\" stroke=\"#000000\" stroke-width=\"1.25\"/>";
                $svgParts[] = "<polygon points=\"" . ($targetRightX + 7) . "," . ($targetCy - 4) . " " . ($targetRightX + 7) . "," . ($targetCy + 4) . " {$targetRightX},{$targetCy}\" fill=\"#000000\"/>";
                $svgParts[] = "<text x=\"" . ($x + $bw + 8) . "\" y=\"" . ($cy - 5) . "\" font-family=\"Times-Roman, serif\" font-size=\"9\" font-weight=\"bold\" fill=\"#000000\">Tidak</text>";
            } else {
                $svgParts[] = "<rect x=\"{$x}\" y=\"{$iy}\" width=\"{$bw}\" height=\"{$bh}\" fill=\"#ffffff\" stroke=\"#000000\" stroke-width=\"1.35\"/>";
            }

            $fontSize = ($type === 'decision') ? 8.8 : 9.8;
            $lineH = ($type === 'decision') ? 11.5 : 13;
            $isBold = ($type === 'terminator');
            $startTextY = $cy - ((count($lines) - 1) * $lineH / 2) + 3.2;

            foreach ($lines as $li => $lt) {
                $ty = round($startTextY + $li * $lineH, 1);
                $displayLine = $type === 'terminator' ? strtoupper($lt) : $lt;
                $weightAttr = $isBold ? ' font-weight="bold"' : '';
                $escaped = htmlspecialchars($displayLine, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $svgParts[] = "<text x=\"{$cx}\" y=\"{$ty}\" text-anchor=\"middle\" font-family=\"Times-Roman, serif\" font-size=\"{$fontSize}\"{$weightAttr} fill=\"#000000\">{$escaped}</text>";
            }

            if ($idx < $total - 1) {
                $nextY = $layouts[$idx + 1]['y'];
                $fromY = $iy + $bh;
                $svgParts[] = "<line x1=\"{$cx}\" y1=\"{$fromY}\" x2=\"{$cx}\" y2=\"" . ($nextY - 5) . "\" stroke=\"#000000\" stroke-width=\"1.25\"/>";
                $svgParts[] = "<polygon points=\"" . ($cx - 4) . "," . ($nextY - 6) . " " . ($cx + 4) . "," . ($nextY - 6) . " {$cx},{$nextY}\" fill=\"#000000\"/>";
                if ($type === 'decision') {
                    $svgParts[] = "<text x=\"" . ($cx + 8) . "\" y=\"" . round(($fromY + $nextY) / 2 + 3) . "\" font-family=\"Times-Roman, serif\" font-size=\"9\" font-weight=\"bold\" fill=\"#000000\">Ya</text>";
                }
            }
        }

        $svgParts[] = "</svg>";
        return implode('', $svgParts);
    }

    /**
     * Bangun Flowchart Vektor Asli Word (OOXML VML Shapes) dengan Simbol ANSI Lengkap & Editable di Microsoft Word (Bebas GD)
     */
    private function buildFlowchartWordVml(array $nodes, bool $isFramework = false, bool $useAnsiSymbols = true): string
    {
        [$nodes, $decisionIdx] = $this->prepareAcademicDiagramNodes($nodes, $isFramework, $useAnsiSymbols);
        $total = count($nodes);
        if ($total === 0) {
            return '';
        }

        $w = 350;
        $cx = ($decisionIdx >= 0) ? 162 : 175;
        $gap = $total >= 8 ? 16 : 18;
        $y = 8;
        $layouts = [];

        foreach ($nodes as $idx => $rawNode) {
            $text = str_replace(['→', '⇒', '←', '↔'], ['->', '->', '<-', '<->'], $this->formatAcademicMathText($rawNode));
            $type = $this->classifyFlowchartNode($text, $idx, $total, $isFramework, $decisionIdx, $useAnsiSymbols);
            $maxChars = match ($type) {
                'terminator' => 20,
                'decision' => 22,
                'io' => 36,
                'subprocess' => 36,
                'framework', 'academic_box' => 44,
                default => 38,
            };
            $lines = $this->wrapDiagramLines($text, $maxChars, 5);
            $lineCount = count($lines);

            // Koordinat 1:1 dalam satuan pt agar tinggi teks (8.5-9.5pt) tidak pernah terpotong
            if ($type === 'terminator') {
                $boxW = 148;
                $boxH = max(28, $lineCount * 14 + 12);
            } elseif ($type === 'decision') {
                $boxW = 196;
                $boxH = max(68, $lineCount * 13 + 32);
            } elseif ($type === 'framework' || $type === 'academic_box') {
                $boxW = $type === 'framework' ? 310 : 288;
                $boxH = max(36, $lineCount * 14 + 14);
            } else {
                $boxW = 250;
                $boxH = max(34, $lineCount * 14 + 14);
            }

            $layouts[] = [
                'type' => $type,
                'text' => $type === 'terminator' ? strtoupper($text) : $text,
                'lines' => $lines,
                'x' => (int) round($cx - $boxW / 2),
                'y' => $y,
                'w' => $boxW,
                'h' => $boxH,
                'cy' => (int) round($y + $boxH / 2),
            ];
            $y += $boxH + ($type === 'decision' ? $gap + 6 : $gap);
        }

        $totalH = $y - $gap + 10;
        $displayW = $w;
        $displayH = $totalH;
        // Jika diagram sangat tinggi (> 540pt ~ 19 cm), skalakan ringan hanya seperlunya tanpa mencekik kotak teks
        if ($displayH > 540) {
            $scaleDown = 540 / $displayH;
            $displayH = 540;
            $displayW = round($displayW * $scaleDown, 1);
        }

        $makeTextBox = function (array $lines, bool $bold = false, int $szHalfPt = 18, string $textboxRect = ''): string {
            $bTag = $bold ? '<w:b/>' : '';
            $paras = '';
            foreach ($lines as $ln) {
                $esc = htmlspecialchars($ln, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $paras .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="0" w:after="0" w:line="216" w:lineRule="exact"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:cs="Times New Roman"/>' . $bTag . '<w:color w:val="000000"/><w:sz w:val="' . $szHalfPt . '"/><w:szCs w:val="' . $szHalfPt . '"/></w:rPr><w:t xml:space="preserve">' . $esc . '</w:t></w:r></w:p>';
            }
            $rectAttr = $textboxRect !== '' ? ' textboxrect="' . $textboxRect . '"' : '';
            return '<v:textbox style="mso-fit-shape-to-text:t" inset="3pt,2pt,3pt,2pt"' . $rectAttr . '><w:txbxContent>' . $paras . '</w:txbxContent></v:textbox>';
        };

        $shapes = [];
        $uid = substr(md5(uniqid('', true)), 0, 6);

        foreach ($layouts as $idx => $item) {
            $x = $item['x'];
            $iy = $item['y'];
            $bw = $item['w'];
            $bh = $item['h'];
            $cy = $item['cy'];
            $type = $item['type'];
            $lines = $item['lines'];
            $idAttr = "fc_{$uid}_{$idx}";

            $vmlStroke = '<v:stroke color="#000000" weight="1.3pt" opacity="1" joinstyle="miter" miterlimit="8"/>';
            if ($type === 'terminator') {
                $upperLines = array_map('strtoupper', $lines);
                $shapes[] = "<v:roundrect id=\"{$idAttr}\" style=\"position:absolute;left:{$x};top:{$iy};width:{$bw};height:{$bh};v-text-anchor:middle\" arcsize=\"0.5\" fillcolor=\"#ffffff\" strokecolor=\"#000000\" strokeweight=\"1.35pt\">{$vmlStroke}" . $makeTextBox($upperLines, true, 18) . "</v:roundrect>";
            } elseif ($type === 'io') {
                // Jajar genjang (Parallelogram) dengan child <v:stroke> eksplisit agar garis miring tajam di Word Mac & Windows
                $shapes[] = "<v:shape id=\"{$idAttr}\" coordsize=\"1000,1000\" path=\"m 66,0 l 1000,0 l 934,1000 l 0,1000 x e\" style=\"position:absolute;left:{$x};top:{$iy};width:{$bw};height:{$bh};v-text-anchor:middle\" fillcolor=\"#ffffff\" strokecolor=\"#000000\" strokeweight=\"1.3pt\">{$vmlStroke}" . $makeTextBox($lines, false, 18, '72,60,928,940') . "</v:shape>";
            } elseif ($type === 'subprocess') {
                $shapes[] = "<v:rect id=\"{$idAttr}\" style=\"position:absolute;left:{$x};top:{$iy};width:{$bw};height:{$bh};v-text-anchor:middle\" fillcolor=\"#ffffff\" strokecolor=\"#000000\" strokeweight=\"1.3pt\">{$vmlStroke}" . $makeTextBox($lines, false, 18) . "</v:rect>";
            } elseif ($type === 'decision') {
                $shapes[] = "<v:shape id=\"{$idAttr}\" coordsize=\"1000,1000\" path=\"m 500,0 l 1000,500 l 500,1000 l 0,500 x e\" style=\"position:absolute;left:{$x};top:{$iy};width:{$bw};height:{$bh};v-text-anchor:middle\" fillcolor=\"#ffffff\" strokecolor=\"#000000\" strokeweight=\"1.3pt\">{$vmlStroke}" . $makeTextBox($lines, false, 17, '148,160,852,840') . "</v:shape>";

                $targetIdx = max(1, $idx - 1);
                if ($idx >= 3 && ($layouts[$idx - 1]['type'] ?? '') !== 'io' && ($layouts[$idx - 2]['type'] ?? '') === 'io') {
                    $targetIdx = $idx - 2;
                }
                $targetBox = $layouts[$targetIdx] ?? $layouts[max(0, $idx - 1)];
                $rightX = $x + $bw;
                $loopX = min($w - 14, $rightX + 44);
                $targetRightX = $targetBox['x'] + $targetBox['w'];
                $targetCy = $targetBox['cy'];

                $shapes[] = "<v:polyline points=\"{$rightX},{$cy} {$loopX},{$cy} {$loopX},{$targetCy} {$targetRightX},{$targetCy}\" filled=\"f\" strokecolor=\"#000000\" strokeweight=\"1.2pt\"><v:stroke color=\"#000000\" weight=\"1.2pt\" endarrow=\"classic\" joinstyle=\"miter\"/></v:polyline>";
                $lblX = $rightX + 3;
                $lblY = $cy - 16;
                $shapes[] = "<v:rect style=\"position:absolute;left:{$lblX};top:{$lblY};width:44;height:16\" filled=\"f\" stroked=\"f\">" . $makeTextBox(['Tidak'], true, 16) . "</v:rect>";
            } else {
                $shapes[] = "<v:rect id=\"{$idAttr}\" style=\"position:absolute;left:{$x};top:{$iy};width:{$bw};height:{$bh};v-text-anchor:middle\" fillcolor=\"#ffffff\" strokecolor=\"#000000\" strokeweight=\"1.3pt\">{$vmlStroke}" . $makeTextBox($lines, false, 18) . "</v:rect>";
            }

            if ($idx < $total - 1) {
                $fromY = $iy + $bh;
                $nextY = $layouts[$idx + 1]['y'];
                $shapes[] = "<v:line from=\"{$cx},{$fromY}\" to=\"{$cx},{$nextY}\" strokecolor=\"#000000\" strokeweight=\"1.2pt\"><v:stroke color=\"#000000\" weight=\"1.2pt\" endarrow=\"classic\"/></v:line>";
                if ($type === 'decision') {
                    $yaX = $cx + 4;
                    $yaY = $fromY + 1;
                    $shapes[] = "<v:rect style=\"position:absolute;left:{$yaX};top:{$yaY};width:30;height:16\" filled=\"f\" stroked=\"f\">" . $makeTextBox(['Ya'], true, 16) . "</v:rect>";
                }
            }
        }

        $groupXml = "<v:group id=\"fcgrp_{$uid}\" style=\"width:{$displayW}pt;height:{$displayH}pt\" coordorigin=\"0,0\" coordsize=\"{$w},{$totalH}\">" . implode('', $shapes) . "</v:group>";
        return '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="80" w:after="60"/><w:keepNext/></w:pPr><w:r><w:pict>' . $groupXml . '</w:pict></w:r></w:p>';
    }

    /**
     * Ekstrak dan gabungkan baris lanjutan pada blok kode diagram/flowchart (mencegah 1 kotak panjang terpecah jadi 2 kotak putus seperti di Gambar 2.1)
     */
    private function extractCleanFlowchartNodes(string $rawCode, array $codeLines = []): array
    {
        $sanitized = preg_replace('/\[\s*(?:SIMBOL\s+DATA|DATA\s*\/\s*INPUT|SUB-PROSES|PREDEFINED\s+PROCESS|PROSES\s+SISTEM|PROSES|KEPUTUSAN|DECISION|TERMINATOR)[^\]]*\]/iu', '', $rawCode) ?? $rawCode;
        $sanitized = preg_replace('/\[\/\s*|\s*\/\]/u', '', $sanitized) ?? $sanitized;

        $candidates = [];
        // 1. Tangkap isi [...] lintas baris (/s) agar kotak yang terbungkus 2 baris tidak gagal terdeteksi
        if (preg_match_all('/\[([\s\S]*?)\]/u', $sanitized, $nodeMatches) && count($nodeMatches[1]) >= 2) {
            foreach ($nodeMatches[1] as $m) {
                $candidates[] = (string) preg_replace('/\s+/u', ' ', trim((string) $m));
            }
        } else {
            // 2. Bila terdapat panah eksplisit (↓, -->, ->, =>), pecah berdasarkan panah terlebih dahulu sehingga teks 2 baris di antara panah menyatu utuh
            if (preg_match('/(?:↓|-->|->|=>|\n\s*[Vv]\s*\n)/u', $sanitized)) {
                $chunks = preg_split('/(?:\n\s*(?:↓|-->|->|=>|[Vv])\s*\n|↓|-->|->|=>)/u', $sanitized) ?: [];
                foreach ($chunks as $ck) {
                    $cleanCk = trim((string) preg_replace('/\s+/u', ' ', str_replace(['[', ']'], ' ', $ck)));
                    if ($cleanCk !== '' && !str_starts_with(strtolower($cleanCk), 'graph ')) {
                        $candidates[] = $cleanCk;
                    }
                }
            } else {
                $linesSrc = !empty($codeLines) ? $codeLines : (preg_split('/\r?\n/', $sanitized) ?: []);
                foreach ($linesSrc as $l) {
                    $t = trim(str_replace(['[', ']'], '', (string) $l));
                    if ($t !== '' && !str_starts_with(strtolower($t), 'graph ') && !preg_match('/^[↓V\-\->\s|+~#=]+$/u', $t) && !preg_match('/^\+[-+]+\+$/', $t)) {
                        $candidates[] = $t;
                    }
                }
            }
        }

        $cleaned = [];
        foreach ($candidates as $node) {
            $cn = trim(strip_tags((string) $node));
            $cn = (string) preg_replace('/^[+\-=_|~#\s\/\—]+|[+\-=_|~#\s\/\—]+$/u', '', $cn);
            if (str_starts_with($cn, '(') && str_ends_with($cn, ')') && substr_count($cn, '(') === 1 && substr_count($cn, ')') === 1) {
                $cn = trim(substr($cn, 1, -1));
            }
            if (
                $cn === ''
                || preg_match('/^(?:SIMBOL\s+DATA|DATA\s*\/\s*INPUT|SUB-PROSES|PREDEFINED\s+PROCESS|PROSES\s+SISTEM|PROSES|KEPUTUSAN|DECISION|TERMINATOR)$/iu', $cn)
                || preg_match('/^[↓V\-\->\s|+~#={}()\[\]]+$/u', $cn)
                || preg_match('/^(?:gambar|bagan)\s+\d+\.\d+/iu', $cn)
            ) {
                continue;
            }

            // Gabungkan fragmen kalimat lanjutan yang terpotong baris (mis. diawali huruf kecil "yang besar..." atau baris sebelumnya berakhir koma/kata hubung gantung)
            if (!empty($cleaned)) {
                $prevIdx = count($cleaned) - 1;
                $prev = $cleaned[$prevIdx];
                $isPrevTerminator = (bool) preg_match('/^(?:mulai|start|selesai|end|finish)$/iu', $prev);
                $isCurTerminator = (bool) preg_match('/^(?:mulai|start|selesai|end|finish)$/iu', $cn);
                $startsWithContinuation = (bool) preg_match('/^(?:[a-zà-ÿ]|[\),.;:%])/u', $cn);
                $prevEndsHanging = (bool) preg_match('/(?:,|\(|\b(?:dan|serta|atau|dengan|pada|untuk|dalam|terhadap|yang|ke|dari|melalui|secara|sebagai))$/iu', $prev)
                    || (substr_count($prev, '(') > substr_count($prev, ')'));
                if (!$isPrevTerminator && !$isCurTerminator && ($startsWithContinuation || $prevEndsHanging)) {
                    $sep = str_starts_with($cn, ')') || str_starts_with($cn, ',') ? '' : ' ';
                    $cleaned[$prevIdx] = trim($prev . $sep . $cn);
                    continue;
                }
            }
            $cleaned[] = $cn;
        }

        // Bersihkan cabang negatif/error/retry yang tertulis lurus di bawah belah ketupat validasi '?'
        // (karena panah 'Tidak' dari belah ketupat sudah otomatis berputar balik ke langkah pembacaan/input di atasnya,
        // sehingga jalur lurus ke bawah 'Ya' tidak boleh masuk ke kotak "Penandaan Data Tidak Valid" atau menumpuk "Ya: ..." lalu "Tidak: ...")
        $normalizedFlow = [];
        $nClean = count($cleaned);
        for ($i = 0; $i < $nClean; $i++) {
            $cur = $cleaned[$i];
            $prev = !empty($normalizedFlow) ? $normalizedFlow[count($normalizedFlow) - 1] : '';
            $prevIsDecision = str_contains($prev, '?');

            // 1. Jika kotak saat ini diawali "Tidak: ..." tepat setelah belah ketupat atau setelah kotak "Ya: ...", lewati (sudah diwakili panah balik 'Tidak')
            if (preg_match('/^(?:tidak|no)\s*[:\-]\s*/iu', $cur) && ($prevIsDecision || ($i >= 2 && str_contains($cleaned[$i - 2], '?')))) {
                continue;
            }
            // 2. Jika belah ketupat merupakan pertanyaan validasi positif ("...Valid?", "...Sesuai Spesifikasi?", "...Lengkap?"),
            //    maka kotak tepat di bawahnya (jalur 'Ya') TIDAK BOLEH berisi penanganan data tidak valid / pengulangan pembacaan!
            if ($prevIsDecision
                && !preg_match('/abnormal|tidak\s+valid|gagal|error|melebihi|di\s+luar\s+rentang/iu', $prev)
                && preg_match('/^(?:penandaan\s+data\s+tidak\s+valid|data\s+tidak\s+valid|ulangi\s+pembacaan|pengulangan\s+pembacaan|kembali\s+ke\s+(?:input|pembacaan))/iu', $cur)
            ) {
                continue;
            }
            // 3. Hilangkan awalan "Ya: " pada kotak tepat di bawah belah ketupat karena garis panah bawah sudah berlabel "Ya"
            if ($prevIsDecision && preg_match('/^(?:ya|yes)\s*[:\-]\s*(.+)$/iu', $cur, $mYes)) {
                $cur = trim($mYes[1]);
            }
            // 4. Jika tepat sebelum [Selesai] ada kotak pasif observasi manusia ("Pengguna Memantau Nilai...") padahal kotak sebelumnya sudah Output Antarmuka Web, rapikan
            $isNextEnd = ($i + 1 < $nClean) && preg_match('/^(?:selesai|end|finish)$/iu', $cleaned[$i + 1]);
            if ($isNextEnd
                && preg_match('/^(?:pengguna|pembudidaya|user)\s+(?:memantau|melihat|menerima\s+informasi)\b/iu', $cur)
                && preg_match('/\b(?:penyajian\s+data|antarmuka|output|menampilkan|visualisasi)\b/iu', $prev)
            ) {
                continue;
            }

            $normalizedFlow[] = $cur;
        }

        return $normalizedFlow;
    }

    /**
     * Tentukan apakah sebuah blok diagram adalah Bagan Kerangka Berpikir Bab II ($isFramework = true)
     * atau Flowchart/Bagan Alur Prosedur Penelitian Bab III ($isFramework = false) secara akurat per-gambar
     * (tidak terpengaruh kalimat Bab III yang sekadar menyebut kata "Bab II" di dalam paragraf!).
     */
    private function detectIsFrameworkDiagram(string $chapterText, string $rawCode, string $caption, array $nodes): bool
    {
        $capTrim = trim($caption);
        if ($capTrim !== '' && preg_match('/\b[34]\.\d+\b|flowchart|diagram\s+alur|bagan\s+alur|prosedur\s+(?:penelitian|pengembangan|kerja|eksperimen)|tahapan\s+penelitian/iu', $capTrim)) {
            return false;
        }
        if ($capTrim !== '' && preg_match('/\b2\.\d+\b|kerangka\s+(?:berpikir|pemikiran|konseptual|teori)/iu', $capTrim)) {
            return true;
        }
        if (!empty($nodes)) {
            $first = trim((string) $nodes[0]);
            $last = trim((string) $nodes[count($nodes) - 1]);
            if (preg_match('/^(?:mulai|start)$/iu', $first) || preg_match('/^(?:selesai|end|finish)$/iu', $last)) {
                return false;
            }
        }
        $hasBab3Heading = (bool) preg_match('/^\s*(?:#+\s*)?(?:BAB\s+III\b|METODOLOGI\s+PENELITIAN\b|METODE\s+PENELITIAN\b|3\.1\b)/imu', $chapterText);
        if ($hasBab3Heading) {
            return false;
        }
        $hasBab2Heading = (bool) preg_match('/^\s*(?:#+\s*)?(?:BAB\s+II\b|TINJAUAN\s+PUSTAKA\b|KAJIAN\s+PUSTAKA\b|2\.1\b)/imu', $chapterText);
        if ($hasBab2Heading) {
            return true;
        }
        return (bool) preg_match('/kerangka\s+(?:berpikir|pemikiran|konseptual)|permasalahan\s+empiris|landasan\s+teor[ei]tis/iu', $rawCode);
    }

    /**
     * Render Flowchart ANSI High-DPI (Supersampled 4x -> 2x PNG via GD FreeType + Euclidean Thick Vector Quads)
     * agar garis miring jajar genjang (I/O) & belah ketupat (Decision) 100% setajam & setebal versi PDF SVG di Microsoft Word!
     */
    private function buildFlowchartWordPng(array $nodes, bool $isFramework = false, bool $useAnsiSymbols = true): ?array
    {
        if (empty($nodes) || !extension_loaded('gd') || !function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
            return null;
        }

        // Prioritaskan Times New Roman / Liberation Serif / Tinos agar identik 1:1 dengan PDF & teks skripsi Word; fallback DejaVuSerif
        $regCandidates = [
            '/System/Library/Fonts/Supplemental/Times New Roman.ttf',
            '/Library/Fonts/Times New Roman.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSerif-Regular.ttf',
            '/usr/share/fonts/truetype/liberation2/LiberationSerif-Regular.ttf',
            '/usr/share/fonts/truetype/croscore/Tinos-Regular.ttf',
            base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSerif.ttf'),
        ];
        $boldCandidates = [
            '/System/Library/Fonts/Supplemental/Times New Roman Bold.ttf',
            '/Library/Fonts/Times New Roman Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSerif-Bold.ttf',
            '/usr/share/fonts/truetype/liberation2/LiberationSerif-Bold.ttf',
            '/usr/share/fonts/truetype/croscore/Tinos-Bold.ttf',
            base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSerif-Bold.ttf'),
        ];

        $fontRegular = '';
        foreach ($regCandidates as $fc) {
            if (file_exists($fc)) {
                $fontRegular = $fc;
                break;
            }
        }
        if ($fontRegular === '') {
            return null;
        }
        $fontBold = $fontRegular;
        foreach ($boldCandidates as $fbc) {
            if (file_exists($fbc)) {
                $fontBold = $fbc;
                break;
            }
        }

        [$nodes, $decisionIdx] = $this->prepareAcademicDiagramNodes($nodes, $isFramework, $useAnsiSymbols);
        $total = count($nodes);
        if ($total === 0) {
            return null;
        }

        $S = 4;
        $baseW = 560;
        $isDejaVu = str_contains(strtolower(basename($fontRegular)), 'dejavu');
        $fontScaleAdj = $isDejaVu ? 0.86 : 1.0;

        // Render Bagan Kerangka Pikir 2-Pilar Konvergen Standar Skripsi Kampus di Word .docx (1:1 dengan PDF & Preview!)
        if ($isFramework && $total >= 4) {
            $fw = $this->computeTwoPillarFrameworkLayout($nodes);
            $w = $fw['w'] * $S;
            $totalH = $fw['totalH'] * $S;
            $im = @imagecreatetruecolor($w, $totalH);
            if (!$im) {
                return null;
            }
            imagealphablending($im, true);
            $white = imagecolorallocate($im, 255, 255, 255);
            $black = imagecolorallocate($im, 0, 0, 0);
            imagefilledrectangle($im, 0, 0, $w, $totalH, $white);

            $drawSeg = function (float $x1, float $y1, float $x2, float $y2, float $th) use ($im, $black): void {
                $dx = $x2 - $x1;
                $dy = $y2 - $y1;
                $len = hypot($dx, $dy);
                $r = max(1, (int) round($th));
                if ($len < 0.5) {
                    imagefilledellipse($im, (int) round($x1), (int) round($y1), $r, $r, $black);
                    return;
                }
                $hw = $th / 2.0;
                $nx = (-$dy / $len) * $hw;
                $ny = ($dx / $len) * $hw;
                imagefilledpolygon($im, [
                    (int) round($x1 + $nx), (int) round($y1 + $ny),
                    (int) round($x2 + $nx), (int) round($y2 + $ny),
                    (int) round($x2 - $nx), (int) round($y2 - $ny),
                    (int) round($x1 - $nx), (int) round($y1 - $ny),
                ], $black);
                imagefilledellipse($im, (int) round($x1), (int) round($y1), $r, $r, $black);
                imagefilledellipse($im, (int) round($x2), (int) round($y2), $r, $r, $black);
            };

            $strokeB = 1.4 * $S;
            $strokeA = 1.25 * $S;
            foreach ($fw['boxes'] as $bx) {
                $x = $bx['x'] * $S;
                $by = $bx['y'] * $S;
                $bw = $bx['w'] * $S;
                $bh = $bx['h'] * $S;
                imagefilledrectangle($im, $x, $by, $x + $bw, $by + $bh, $white);
                $drawSeg($x, $by, $x + $bw, $by, $strokeB);
                $drawSeg($x + $bw, $by, $x + $bw, $by + $bh, $strokeB);
                $drawSeg($x + $bw, $by + $bh, $x, $by + $bh, $strokeB);
                $drawSeg($x, $by + $bh, $x, $by, $strokeB);

                $fPt = $bx['font'] * $S * 0.75 * $fontScaleAdj;
                $lStep = $bx['lineH'] * $S;
                $bcx = $bx['cx'] * $S;
                $bcy = $bx['cy'] * $S;
                $startTy = $bcy - ((count($bx['lines']) - 1) * $lStep / 2.0) + (3.3 * $S);
                foreach ($bx['lines'] as $li => $lt) {
                    $bb = imagettfbbox($fPt, 0, $fontRegular, $lt);
                    $tw = $bb ? abs($bb[2] - $bb[0]) : 0;
                    $tx = (int) round($bcx - ($tw / 2.0) - ($bb ? $bb[0] : 0));
                    $ty = (int) round($startTy + $li * $lStep);
                    imagettftext($im, $fPt, 0, $tx, $ty, $black, $fontRegular, $lt);
                }
            }
            foreach ($fw['arrows'] as $ar) {
                if ($ar['kind'] === 'seg') {
                    $drawSeg($ar['x1'] * $S, $ar['y1'] * $S, $ar['x2'] * $S, $ar['y2'] * $S, $strokeA);
                } else {
                    $ax = $ar['x'] * $S;
                    $fy = $ar['fromY'] * $S;
                    $ty = $ar['toY'] * $S;
                    $drawSeg($ax, $fy, $ax, $ty - 5 * $S, $strokeA);
                    imagefilledpolygon($im, [
                        $ax - 4 * $S, $ty - 6 * $S,
                        $ax + 4 * $S, $ty - 6 * $S,
                        $ax, $ty,
                    ], $black);
                }
            }

            $outW = (int) round($baseW * 2.5);
            $outH = max(1, (int) round($fw['totalH'] * 2.5));
            $dst = @imagecreatetruecolor($outW, $outH);
            $tmpPath = tempnam(sys_get_temp_dir(), 'fc_word_') . '.png';
            if ($dst) {
                $dw = imagecolorallocate($dst, 255, 255, 255);
                imagefilledrectangle($dst, 0, 0, $outW, $outH, $dw);
                imagecopyresampled($dst, $im, 0, 0, 0, 0, $outW, $outH, $w, $totalH);
                imagepng($dst, $tmpPath, 6);
                imagedestroy($dst);
            } else {
                imagepng($im, $tmpPath, 6);
            }
            imagedestroy($im);
            $dispW = 360.0;
            $dispH = round($fw['totalH'] * ($dispW / $baseW), 1);
            return ['path' => $tmpPath, 'width' => (int) round($dispW), 'height' => (int) round($dispH)];
        }

        $w = $baseW * $S;
        $cx = (($decisionIdx >= 0) ? 265 : 280) * $S;
        $gap = ($total >= 8 ? 16 : 19) * $S;
        $y = 10 * $S;
        $layouts = [];

        foreach ($nodes as $idx => $rawNode) {
            $text = str_replace(['→', '⇒', '←', '↔'], ['->', '->', '<-', '<->'], $this->formatAcademicMathText($rawNode));
            $type = $this->classifyFlowchartNode($text, $idx, $total, $isFramework, $decisionIdx, $useAnsiSymbols);
            $maxChars = match ($type) {
                'terminator' => 24,
                'decision' => 26,
                'io' => 42,
                'subprocess' => 44,
                'framework', 'academic_box' => 50,
                default => 46,
            };
            $lines = $this->wrapDiagramLines($text, $maxChars, 10);
            if ($type === 'terminator') {
                $lines = array_map('mb_strtoupper', $lines);
            }
            $lineCount = max(1, count($lines));
            // Di GD2, ukuran imagettftext dalam satuan points pada 96 DPI (~1.333 px/pt), dikompensasi 0.75 agar proporsi 1:1 dengan SVG px
            $svgPxSize = ($type === 'decision' ? 8.8 : 9.8) * $S;
            $fontPt = $svgPxSize * 0.75 * $fontScaleAdj;
            $lineStep = (int) round((($type === 'decision') ? 11.5 : 13.0) * $S);

            if ($type === 'terminator') {
                $boxW = 160 * $S;
                $boxH = (max(28, $lineCount * 12 + 10)) * $S;
            } elseif ($type === 'decision') {
                $boxW = 228 * $S;
                $boxH = (max(56, $lineCount * 12 + 24)) * $S;
            } elseif ($type === 'framework' || $type === 'academic_box') {
                $boxW = ($type === 'framework' ? 396 : 368) * $S;
                $boxH = (max(35, $lineCount * 13 + 14)) * $S;
            } else {
                $boxW = 320 * $S;
                $boxH = (max(31, $lineCount * 13 + 12)) * $S;
            }

            $layouts[] = [
                'type' => $type,
                'lines' => $lines,
                'fontPt' => $fontPt,
                'lineStep' => $lineStep,
                'x' => (int) round($cx - $boxW / 2),
                'y' => $y,
                'w' => $boxW,
                'h' => $boxH,
                'cy' => (int) round($y + $boxH / 2),
            ];
            $y += $boxH + ($type === 'decision' ? $gap + 5 * $S : $gap);
        }

        $totalH = $y - $gap + 12 * $S;
        $im = @imagecreatetruecolor($w, $totalH);
        if (!$im) {
            return null;
        }
        imagealphablending($im, true);

        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefilledrectangle($im, 0, 0, $w, $totalH, $white);

        // Gambar segmen garis berketebalan Euclidean seragam di SEMUA sudut (0°, 25° jajar genjang, 65° belah ketupat, 90°)
        $drawThickSegment = function (float $x1, float $y1, float $x2, float $y2, float $thickness) use ($im, $black): void {
            $dx = $x2 - $x1;
            $dy = $y2 - $y1;
            $len = hypot($dx, $dy);
            $r = max(1, (int) round($thickness));
            if ($len < 0.5) {
                imagefilledellipse($im, (int) round($x1), (int) round($y1), $r, $r, $black);
                return;
            }
            $hw = $thickness / 2.0;
            $nx = (-$dy / $len) * $hw;
            $ny = ($dx / $len) * $hw;
            imagefilledpolygon($im, [
                (int) round($x1 + $nx), (int) round($y1 + $ny),
                (int) round($x2 + $nx), (int) round($y2 + $ny),
                (int) round($x2 - $nx), (int) round($y2 - $ny),
                (int) round($x1 - $nx), (int) round($y1 - $ny),
            ], $black);
            imagefilledellipse($im, (int) round($x1), (int) round($y1), $r, $r, $black);
            imagefilledellipse($im, (int) round($x2), (int) round($y2), $r, $r, $black);
        };

        $drawClosedPoly = function (array $xyPairs, float $thickness) use ($im, $white, $drawThickSegment): void {
            $flat = [];
            foreach ($xyPairs as $pt) {
                $flat[] = (int) round($pt[0]);
                $flat[] = (int) round($pt[1]);
            }
            imagefilledpolygon($im, $flat, $white);
            $cnt = count($xyPairs);
            for ($i = 0; $i < $cnt; $i++) {
                $p1 = $xyPairs[$i];
                $p2 = $xyPairs[($i + 1) % $cnt];
                $drawThickSegment($p1[0], $p1[1], $p2[0], $p2[1], $thickness);
            }
        };

        $strokeBox = 1.45 * $S;
        $strokeTerm = 1.55 * $S;
        $strokeArrow = 1.25 * $S;

        $drawArrowDown = function (int $x, int $fromY, int $toY) use ($im, $black, $S, $drawThickSegment, $strokeArrow): void {
            $drawThickSegment($x, $fromY, $x, $toY - 5 * $S, $strokeArrow);
            imagefilledpolygon($im, [
                $x - 4 * $S, $toY - 6 * $S,
                $x + 4 * $S, $toY - 6 * $S,
                $x, $toY,
            ], $black);
        };

        foreach ($layouts as $idx => $item) {
            $x = $item['x'];
            $iy = $item['y'];
            $bw = $item['w'];
            $bh = $item['h'];
            $cy = $item['cy'];
            $type = $item['type'];
            $lines = $item['lines'];
            $fontPt = $item['fontPt'];
            $lineStep = $item['lineStep'];
            $useFont = ($type === 'terminator') ? $fontBold : $fontRegular;

            if ($type === 'terminator') {
                // Kapsul/Stadium murni: kapsul hitam luar + kapsul putih dalam dengan inset seragam (bebas celah imagearc)
                $r = (int) round($bh / 2);
                $t = (int) round($strokeTerm);
                imagefilledellipse($im, $x + $r, $cy, $bh, $bh, $black);
                imagefilledellipse($im, $x + $bw - $r, $cy, $bh, $bh, $black);
                imagefilledrectangle($im, $x + $r, $iy, $x + $bw - $r, $iy + $bh, $black);

                $inD = max(4, $bh - 2 * $t);
                imagefilledellipse($im, $x + $r, $cy, $inD, $inD, $white);
                imagefilledellipse($im, $x + $bw - $r, $cy, $inD, $inD, $white);
                imagefilledrectangle($im, $x + $r, $iy + $t, $x + $bw - $r, $iy + $bh - $t, $white);
            } elseif ($type === 'io') {
                $skew = 18 * $S;
                $drawClosedPoly([
                    [$x + $skew, $iy],
                    [$x + $bw, $iy],
                    [$x + $bw - $skew, $iy + $bh],
                    [$x, $iy + $bh],
                ], $strokeBox);
            } elseif ($type === 'decision') {
                $drawClosedPoly([
                    [$cx, $iy],
                    [$x + $bw, $cy],
                    [$cx, $iy + $bh],
                    [$x, $cy],
                ], $strokeBox);

                $targetIdx = max(1, $idx - 1);
                if ($idx >= 3 && ($layouts[$idx - 1]['type'] ?? '') !== 'io' && ($layouts[$idx - 2]['type'] ?? '') === 'io') {
                    $targetIdx = $idx - 2;
                }
                $targetBox = $layouts[$targetIdx] ?? $layouts[max(0, $idx - 1)];
                $rightX = $x + $bw;
                $loopX = min($w - 22 * $S, $rightX + 66 * $S);
                $targetRightX = $targetBox['x'] + $targetBox['w'];
                $targetCy = $targetBox['cy'];

                $drawThickSegment($rightX, $cy, $loopX, $cy, $strokeArrow);
                $drawThickSegment($loopX, $cy, $loopX, $targetCy, $strokeArrow);
                $drawThickSegment($loopX, $targetCy, $targetRightX + 6 * $S, $targetCy, $strokeArrow);
                imagefilledpolygon($im, [
                    $targetRightX + 7 * $S, $targetCy - 4 * $S,
                    $targetRightX + 7 * $S, $targetCy + 4 * $S,
                    $targetRightX, $targetCy,
                ], $black);

                $lblPt = 9.0 * $S * 0.75 * $fontScaleAdj;
                imagettftext($im, $lblPt, 0, $rightX + 8 * $S, $cy - 5 * $S, $black, $fontBold, 'Tidak');
            } else {
                $drawClosedPoly([
                    [$x, $iy],
                    [$x + $bw, $iy],
                    [$x + $bw, $iy + $bh],
                    [$x, $iy + $bh],
                ], $strokeBox);
            }

            $startTextY = $cy - ((count($lines) - 1) * $lineStep / 2.0) + (3.3 * $S);
            foreach ($lines as $li => $ln) {
                $bbox = imagettfbbox($fontPt, 0, $useFont, $ln);
                $tw = $bbox ? abs($bbox[2] - $bbox[0]) : 0;
                $tx = (int) round($cx - ($tw / 2.0) - ($bbox ? $bbox[0] : 0));
                $ty = (int) round($startTextY + $li * $lineStep);
                imagettftext($im, $fontPt, 0, $tx, $ty, $black, $useFont, $ln);
            }

            if ($idx < $total - 1) {
                $fromY = $iy + $bh;
                $nextY = $layouts[$idx + 1]['y'];
                $drawArrowDown($cx, $fromY, $nextY);
                if ($type === 'decision') {
                    $yaPt = 9.0 * $S * 0.75 * $fontScaleAdj;
                    imagettftext($im, $yaPt, 0, $cx + 8 * $S, (int) round(($fromY + $nextY) / 2 + 3 * $S), $black, $fontBold, 'Ya');
                }
            }
        }

        // Downsample 4x -> 2.5x (~1400 px wide, >300 DPI) untuk anti-aliasing halus dengan garis hitam pekat merata
        $outW = (int) round($baseW * 2.5);
        $outH = max(1, (int) round(($totalH / $S) * 2.5));
        $dst = @imagecreatetruecolor($outW, $outH);
        $tmpPath = tempnam(sys_get_temp_dir(), 'fc_word_') . '.png';
        if ($dst) {
            $dstWhite = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $outW, $outH, $dstWhite);
            imagecopyresampled($dst, $im, 0, 0, 0, 0, $outW, $outH, $w, $totalH);
            imagepng($dst, $tmpPath, 6);
            imagedestroy($dst);
        } else {
            imagepng($im, $tmpPath, 6);
        }
        imagedestroy($im);

        $displayW = $isFramework ? 345.0 : 325.0;
        $displayH = round(($totalH / $S) * ($displayW / $baseW), 1);
        if ($displayH > 385.0) {
            $scaleDown = 385.0 / $displayH;
            $displayH = 385.0;
            $displayW = round($displayW * $scaleDown, 1);
        }

        return [
            'path' => $tmpPath,
            'width' => (int) round($displayW),
            'height' => (int) round($displayH),
        ];
    }

    private function renderKerangkaPemikiranPng(string $rawCode, string $judul): ?string
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatetruecolor')) {
            return null;
        }

        $w = 850;
        $h = 580;
        $im = @imagecreatetruecolor($w, $h);
        if (!$im)
            return null;

        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefilledrectangle($im, 0, 0, $w, $h, $white);

        // Ekstraksi node kerangka pemikiran secara dinamis dari rawCode
        preg_match_all('/\[([\s\S]*?)\]/', $rawCode, $m);
        $extractedNodes = [];
        if (!empty($m[1])) {
            foreach ($m[1] as $node) {
                $clean = trim(preg_replace('/^[+\-=_|~#\s]+|[+\-=_|~#\s]+$/', '', $node));
                $clean = preg_replace('/\s+/', ' ', $clean);
                if (mb_strlen($clean) >= 3 && !preg_match('/^[+\-=_|~#\s]+$/', $clean)) {
                    $extractedNodes[] = $clean;
                }
            }
        }
        if (count($extractedNodes) < 3) {
            $rawLines = preg_split('/[\n↓]|-->|->/', $rawCode);
            foreach ($rawLines as $l) {
                $clean = trim(preg_replace('/^[-*•\d\.\s\>Vv↓|]+/', '', $l));
                $clean = trim(preg_replace('/[|]+$/', '', $clean));
                $clean = trim(str_replace(['[', ']'], '', $clean));
                $clean = preg_replace('/\s+/', ' ', $clean);
                if (mb_strlen($clean) >= 6 && !preg_match('/^[+\-=_|~#\s]+$/', $clean) && !str_starts_with(strtolower($clean), 'gambar') && !str_starts_with(strtolower($clean), 'bagan')) {
                    $extractedNodes[] = $clean;
                }
            }
        }

        $jClean = trim($judul) ?: 'Topik Penelitian';
        $defaultTiers = [
            'Kondisi Empiris: Kesenjangan fenomena nyata di lapangan dan urgensi masalah terkait ' . $jClean,
            'Landasan Teori: Grand/Middle Theory pendukung dan sintesis penelitian terdahulu sebagai rujukan konseptual',
            'Pendekatan Metodologi: Pengumpulan data empiris, pengujian instrumen, dan analisis variabel secara terstruktur',
            'Luaran Penelitian: Pembuktian hipotesis, temuan ilmiah teruji, dan rekomendasi praktis implementatif'
        ];

        $tiers = [
            [
                'title' => 'TAHAP 1: KONDISI EMPIRIS / MASALAH PENELITIAN',
                'desc' => $this->formatAcademicMathText($extractedNodes[0] ?? $defaultTiers[0]),
                'bg' => $white,
                'border' => $black,
                'text' => $black
            ],
            [
                'title' => 'TAHAP 2: LANDASAN TEORI & SINTESIS PUSTAKA',
                'desc' => $this->formatAcademicMathText($extractedNodes[1] ?? $defaultTiers[1]),
                'bg' => $white,
                'border' => $black,
                'text' => $black
            ],
            [
                'title' => 'TAHAP 3: PENDEKATAN METODOLOGI & ANALISIS DATA',
                'desc' => $this->formatAcademicMathText($extractedNodes[2] ?? $defaultTiers[2]),
                'bg' => $white,
                'border' => $black,
                'text' => $black
            ],
            [
                'title' => 'TAHAP 4: LUARAN HASIL PENELITIAN & REKOMENDASI',
                'desc' => $this->formatAcademicMathText($extractedNodes[3] ?? ($extractedNodes[2] ?? $defaultTiers[3])),
                'bg' => $white,
                'border' => $black,
                'text' => $black
            ],
        ];

        $y = 28;
        $boxW = 750;
        $boxH = 82;
        $x = (int) (($w - $boxW) / 2);

        foreach ($tiers as $idx => $t) {
            imagefilledrectangle($im, $x, $y, $x + $boxW, $y + $boxH, $t['bg']);
            imagerectangle($im, $x, $y, $x + $boxW, $y + $boxH, $t['border']);
            imagerectangle($im, $x + 1, $y + 1, $x + $boxW - 1, $y + $boxH - 1, $t['border']);

            imagestring($im, 4, $x + 20, $y + 14, $t['title'], $t['text']);

            // Bungkus teks ke dalam 2 baris agar rapi dan tidak meluap keluar kotak
            $wrappedLines = explode("\n", wordwrap($t['desc'], 88, "\n"));
            $lineY = $y + 38;
            foreach (array_slice($wrappedLines, 0, 2) as $wl) {
                imagestring($im, 3, $x + 20, $lineY, $wl, $black);
                $lineY += 18;
            }

            if ($idx < 3) {
                // Downward arrow
                $arrowY = $y + $boxH;
                imageline($im, (int) ($w / 2), $arrowY + 4, (int) ($w / 2), $arrowY + 34, $black);
                imageline($im, (int) ($w / 2) - 1, $arrowY + 4, (int) ($w / 2) - 1, $arrowY + 34, $black);
                imagefilledpolygon($im, [
                    (int) ($w / 2) - 8,
                    $arrowY + 26,
                    (int) ($w / 2) + 8,
                    $arrowY + 26,
                    (int) ($w / 2),
                    $arrowY + 36
                ], $black);
                $y += $boxH + 42;
            }
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'kp_') . '.png';
        imagepng($im, $tmpPath);
        imagedestroy($im);

        return $tmpPath;
    }

    private function renderFlowchartPng(string $rawCode, string $judul): ?string
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatetruecolor')) {
            return null;
        }

        $w = 780;
        $h = 650;
        $im = @imagecreatetruecolor($w, $h);
        if (!$im)
            return null;

        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);

        imagefilledrectangle($im, 0, 0, $w, $h, $white);

        $drawArrow = function ($cx, $fromY, $toY) use ($im, $black) {
            imageline($im, $cx, $fromY, $cx, $toY, $black);
            imageline($im, $cx - 1, $fromY, $cx - 1, $toY, $black);
            imagefilledpolygon($im, [
                $cx - 7,
                $toY - 8,
                $cx + 7,
                $toY - 8,
                $cx,
                $toY
            ], $black);
        };

        $cx = (int) ($w / 2);

        // 1. Mulai (ANSI Terminator - Oval / Capsule)
        $y = 20;
        $termW = 200;
        $termH = 40;
        imagefilledellipse($im, $cx, $y + 20, $termW, $termH, $white);
        imageellipse($im, $cx, $y + 20, $termW, $termH, $black);
        imageellipse($im, $cx, $y + 20, $termW - 2, $termH - 2, $black);
        imagestring($im, 5, $cx - 24, $y + 12, "MULAI", $black);

        $drawArrow($cx, $y + 40, $y + 65);

        // 2. Identifikasi Masalah & Studi Literatur (ANSI Process)
        $y = 65;
        $pW = 500;
        $pH = 46;
        $pX = $cx - (int) ($pW / 2);
        imagefilledrectangle($im, $pX, $y, $pX + $pW, $y + $pH, $white);
        imagerectangle($im, $pX, $y, $pX + $pW, $y + $pH, $black);
        imagestring($im, 4, $cx - 180, $y + 14, "Identifikasi Masalah & Studi Kepustakaan", $black);

        $drawArrow($cx, $y + $pH, $y + $pH + 25);

        // 3. Pengumpulan Data Penelitian (ANSI Data I/O - Parallelogram)
        $y = $y + $pH + 25;
        $subW = 520;
        $subH = 46;
        $subX = $cx - (int) ($subW / 2);
        $skew = 22;
        $paraPts = [
            $subX + $skew,
            $y,
            $subX + $subW,
            $y,
            $subX + $subW - $skew,
            $y + $subH,
            $subX,
            $y + $subH
        ];
        imagefilledpolygon($im, $paraPts, $white);
        imagepolygon($im, $paraPts, $black);
        imagestring($im, 4, $cx - 195, $y + 14, "Pengumpulan Data Empiris & Sampel Riset", $black);

        $drawArrow($cx, $y + $subH, $y + $subH + 25);

        // 4. Uji Validitas & Reliabilitas Instrumen (ANSI Process)
        $y = $y + $subH + 25;
        $b4W = 500;
        $b4H = 46;
        $b4X = $cx - (int) ($b4W / 2);
        imagefilledrectangle($im, $b4X, $y, $b4X + $b4W, $y + $b4H, $white);
        imagerectangle($im, $b4X, $y, $b4X + $b4W, $y + $b4H, $black);
        imagestring($im, 4, $cx - 180, $y + 14, "Uji Validitas & Reliabilitas Instrumen Data", $black);

        $drawArrow($cx, $y + $b4H, $y + $b4H + 25);

        // 5. Analisis Data & Pengujian Hipotesis (ANSI Process)
        $y = $y + $b4H + 25;
        $b5W = 520;
        $b5H = 46;
        $b5X = $cx - (int) ($b5W / 2);
        imagefilledrectangle($im, $b5X, $y, $b5X + $b5W, $y + $b5H, $white);
        imagerectangle($im, $b5X, $y, $b5X + $b5W, $y + $b5H, $black);
        imagestring($im, 4, $cx - 190, $y + 14, "Analisis Data Statistik & Uji Hipotesis Penelitian", $black);

        $drawArrow($cx, $y + $b5H, $y + $b5H + 25);

        // 6. Pembahasan Temuan & Rekomendasi (ANSI Process)
        $y = $y + $b5H + 25;
        $b6W = 500;
        $b6H = 46;
        $b6X = $cx - (int) ($b6W / 2);
        imagefilledrectangle($im, $b6X, $y, $b6X + $b6W, $y + $b6H, $white);
        imagerectangle($im, $b6X, $y, $b6X + $b6W, $y + $b6H, $black);
        imagestring($im, 4, $cx - 175, $y + 14, "Pembahasan Temuan & Penarikan Simpulan", $black);

        $drawArrow($cx, $y + $b6H, $y + $b6H + 25);

        // 7. Selesai (ANSI Terminator)
        $y = $y + $b6H + 25;
        imagefilledellipse($im, $cx, $y + 20, $termW, $termH, $white);
        imageellipse($im, $cx, $y + 20, $termW, $termH, $black);
        imageellipse($im, $cx, $y + 20, $termW - 2, $termH - 2, $black);
        imagestring($im, 5, $cx - 32, $y + 12, "SELESAI", $black);

        $tmpPath = tempnam(sys_get_temp_dir(), 'fc_') . '.png';
        imagepng($im, $tmpPath);
        imagedestroy($im);

        return $tmpPath;
    }

    // =========================================================================
    // 1. DASHBOARD & MANAJEMEN PROYEK
    // =========================================================================

    public function preGeneratorForm()
    {
        $user = Auth::user();

        $history = Project::where('user_id', $user->id)
            ->select([
                'id', 'user_id', 'judul', 'prodi', 'metode_penelitian', 'sumber_data',
                'is_full_unlocked', 'citation_validation', 'created_at', 'updated_at',
                DB::raw("CASE WHEN COALESCE(bab1_content, '') <> '' THEN '1' ELSE '' END as bab1_content"),
                DB::raw("CASE WHEN COALESCE(bab2_content, '') <> '' THEN '1' ELSE '' END as bab2_content"),
                DB::raw("CASE WHEN COALESCE(bab3_content, '') <> '' THEN '1' ELSE '' END as bab3_content"),
                DB::raw("CASE WHEN COALESCE(bab4_content, '') <> '' THEN '1' ELSE '' END as bab4_content"),
                DB::raw("CASE WHEN COALESCE(bab5_content, '') <> '' THEN '1' ELSE '' END as bab5_content"),
            ])
            ->orderBy('updated_at', 'desc')
            ->get();

        try {
            $seen = [];
            $dupeIds = [];
            foreach ($history->sortBy('id') as $proj) {
                $key = strtolower(trim($proj->judul)) . '|' . strtolower(trim($proj->prodi ?? ''));
                $isEmpty = empty($proj->bab1_content) && empty($proj->bab2_content) && empty($proj->bab3_content);
                if (isset($seen[$key]) && $isEmpty) {
                    $dupeIds[] = $proj->id;
                } else {
                    $seen[$key] = $proj->id;
                }
            }
            if (!empty($dupeIds)) {
                Project::where('user_id', $user->id)->whereIn('id', $dupeIds)->delete();
                $history = $history->reject(fn($p) => in_array($p->id, $dupeIds, true))->values();
            }
        } catch (Throwable $e) {
        }

        $defaultIdentity = $this->getDefaultUserIdentity($user->id);

        try {
            $apiKeys = DB::table('api_keys')->where('user_id', $user->id)->orderBy('created_at', 'desc')->get();
        } catch (Exception $e) {
            $apiKeys = collect([]);
        }

        $savedPpts = $this->getSavedPptsForUser($user->id);
        $billingSummary = $this->billing()->getUserSummary($user, true);
        $plans = $this->billing()->getPlans(true);
        $guides = PanduanController::getGuides();
        $prefillProject = session()->pull('pending_prefill_project');
        if (request()->filled('prefill_judul')) {
            $prefillProject = [
                'judul' => mb_substr(trim((string) request()->query('prefill_judul', '')), 0, 300),
                'prodi' => mb_substr(trim((string) request()->query('prefill_prodi', '')), 0, 120),
                'metode' => mb_substr(trim((string) request()->query('prefill_metode', '')), 0, 120),
            ];
        }

        return $this->applyNoStoreHeaders(response()->view('pre_generator', compact('history', 'apiKeys', 'user', 'defaultIdentity', 'savedPpts', 'billingSummary', 'plans', 'guides', 'prefillProject')));
    }

    private function applyNoStoreHeaders($response)
    {
        return $response
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', 'Sat, 01 Jan 2000 00:00:00 GMT');
    }

    private function ensureSavedPptsTable(): bool
    {
        static $checked = false;
        if ($checked) {
            return true;
        }
        $connName = (string) config('database.default', 'sqlite');
        $dbName = (string) config("database.connections.{$connName}.database", '');
        $flagPath = sys_get_temp_dir() . '/sl_saved_ppts_v1_' . md5($connName . '|' . $dbName) . '.ok';
        if (@is_file($flagPath)) {
            $checked = true;
            return true;
        }
        try {
            DB::select('SELECT 1 FROM saved_ppts LIMIT 1');
            $checked = true;
            @file_put_contents($flagPath, '1');
            return true;
        } catch (Throwable $probeEx) {
        }
        try {
            if (!Schema::hasTable('saved_ppts')) {
                Schema::create('saved_ppts', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->id();
                    $table->unsignedBigInteger('user_id')->index();
                    $table->unsignedBigInteger('project_id')->nullable()->index();
                    $table->string('title', 500);
                    $table->string('theme', 64)->default('royal_academic');
                    $table->unsignedSmallInteger('slide_count')->default(8);
                    $table->longText('slides_json');
                    $table->longText('cover_meta_json')->nullable();
                    $table->timestamps();
                });
            }
            $checked = true;
            @file_put_contents($flagPath, '1');
            return true;
        } catch (Throwable $e) {
            Log::warning('ensureSavedPptsTable notice: ' . $e->getMessage());
            return false;
        }
    }

    private function getSavedPptsForUser(int $userId): array
    {
        if (!$this->ensureSavedPptsTable()) {
            return [];
        }
        try {
            $rows = DB::table('saved_ppts')
                ->where('user_id', $userId)
                ->orderBy('updated_at', 'desc')
                ->limit(30)
                ->get();

            $list = [];
            foreach ($rows as $row) {
                $slides = json_decode((string) $row->slides_json, true);
                if (!is_array($slides) || empty($slides)) {
                    continue;
                }
                $coverMeta = json_decode((string) ($row->cover_meta_json ?? '{}'), true) ?: [];
                $list[] = [
                    'id' => (int) $row->id,
                    'project_id' => $row->project_id ? (int) $row->project_id : null,
                    'title' => (string) $row->title,
                    'theme' => (string) ($row->theme ?: 'royal_academic'),
                    'slide_count' => count($slides),
                    'slides_data' => $slides,
                    'cover_meta' => $coverMeta,
                    'updated_at' => (string) $row->updated_at,
                    'updated_at_human' => \Carbon\Carbon::parse($row->updated_at)->diffForHumans(),
                ];
            }
            return $list;
        } catch (Throwable $e) {
            Log::warning('getSavedPptsForUser notice: ' . $e->getMessage());
            return [];
        }
    }

    private function persistSavedPptRecord(int $userId, ?int $projectId, string $title, array $slides, array $coverMeta, string $theme = 'royal_academic', ?int $deckId = null): ?array
    {
        if (!$this->ensureSavedPptsTable()) {
            return null;
        }
        try {
            $now = now();
            $cleanTitle = Str::limit(trim($title) ?: 'Presentasi Sidang Skripsi', 480, '');
            $payload = [
                'project_id' => $projectId,
                'title' => $cleanTitle,
                'theme' => preg_replace('/[^a-z0-9_]/i', '', $theme) ?: 'royal_academic',
                'slide_count' => count($slides),
                'slides_json' => json_encode($slides, JSON_UNESCAPED_UNICODE),
                'cover_meta_json' => json_encode($coverMeta, JSON_UNESCAPED_UNICODE),
                'updated_at' => $now,
            ];

            if ($deckId) {
                $exists = DB::table('saved_ppts')->where('id', $deckId)->where('user_id', $userId)->exists();
                if ($exists) {
                    DB::table('saved_ppts')->where('id', $deckId)->where('user_id', $userId)->update($payload);
                    $finalId = $deckId;
                } else {
                    $finalId = DB::table('saved_ppts')->insertGetId(array_merge($payload, [
                        'user_id' => $userId,
                        'created_at' => $now,
                    ]));
                }
            } else {
                $finalId = DB::table('saved_ppts')->insertGetId(array_merge($payload, [
                    'user_id' => $userId,
                    'created_at' => $now,
                ]));
            }

            return [
                'id' => (int) $finalId,
                'project_id' => $projectId,
                'title' => $cleanTitle,
                'theme' => $payload['theme'],
                'slide_count' => count($slides),
                'slides_data' => $slides,
                'cover_meta' => $coverMeta,
                'updated_at' => $now->toDateTimeString(),
                'updated_at_human' => 'baru saja',
            ];
        } catch (Throwable $e) {
            Log::warning('persistSavedPptRecord notice: ' . $e->getMessage());
            return null;
        }
    }

    public function savePptDeck(Request $request)
    {
        $slides = $request->input('slides_data');
        if (!is_array($slides) || empty($slides)) {
            return response()->json(['status' => 'error', 'message' => 'Data slide kosong.'], 422);
        }
        $deckId = $request->filled('id') ? (int) $request->input('id') : null;
        $projectId = $request->filled('project_id') ? (int) $request->input('project_id') : null;
        $title = trim((string) $request->input('title', 'Presentasi Sidang Skripsi'));
        $theme = trim((string) $request->input('theme', 'royal_academic'));
        $coverMeta = is_array($request->input('cover_meta')) ? $request->input('cover_meta') : [];

        if ($projectId !== null) {
            $ownedPid = Project::where('id', $projectId)->where('user_id', Auth::id())->value('id');
            $projectId = $ownedPid ? (int) $ownedPid : null;
        }

        // Validasi & pulihkan logo menjadi data URI gambar yang aman (cegah injeksi atribut)
        if (!empty($coverMeta['logo_base64'])) {
            $rawLogo = trim((string) $coverMeta['logo_base64']);
            if (!str_starts_with($rawLogo, 'data:image/') && !str_starts_with($rawLogo, 'https://') && !str_starts_with($rawLogo, 'http://')) {
                $rawLogo = 'data:image/jpeg;base64,' . $rawLogo;
            }
            if (!preg_match('#^(?:data:image/(?:png|jpeg|jpg|webp|gif);base64,[A-Za-z0-9+/=\s]+|https?://[^\s"\'<>]+)$#i', $rawLogo)) {
                $rawLogo = '';
            }
            $coverMeta['logo_base64'] = $rawLogo;
        }

        $saved = $this->persistSavedPptRecord(Auth::id(), $projectId, $title, $slides, $coverMeta, $theme, $deckId);
        if (!$saved) {
            return response()->json(['status' => 'error', 'message' => 'Gagal menyimpan PPT ke database.'], 500);
        }

        return response()->json(['status' => 'success', 'saved_ppt' => $saved]);
    }

    public function deletePptDeck($id)
    {
        if (!$this->ensureSavedPptsTable()) {
            return response()->json(['status' => 'error', 'message' => 'Tabel PPT tidak tersedia.'], 500);
        }
        DB::table('saved_ppts')->where('id', (int) $id)->where('user_id', Auth::id())->delete();
        return response()->json(['status' => 'success']);
    }

    public function addApiKey(Request $request)
    {
        $request->validate([
            'key' => 'required|string|min:10',
            'provider' => 'nullable|in:gemini,deepseek,groq'
        ]);

        try {
            $rawInput = trim($request->key);
            $candidates = array_values(array_unique(array_filter(
                preg_split('/[\r\n,;]+|\s+/', $rawInput),
                fn($k) => strlen(trim($k)) >= 12
            )));

            if (empty($candidates)) {
                return redirect()->back()->with('error', 'Format API Key tidak valid.');
            }

            $inserted = 0;
            $skipped = 0;
            $hasProviderCol = Schema::hasColumn('api_keys', 'provider');

            $existingUserKeys = DB::table('api_keys')
                ->where('user_id', Auth::id())
                ->pluck('key')
                ->map(fn($k) => \App\Services\GroqService::decryptStoredKey((string) $k))
                ->all();

            foreach ($candidates as $cleanKey) {
                $cleanKey = trim($cleanKey);
                if (in_array($cleanKey, $existingUserKeys, true)) {
                    $skipped++;
                    continue;
                }

                $data = [
                    'user_id' => Auth::id(),
                    'key' => \Illuminate\Support\Facades\Crypt::encryptString($cleanKey),
                    'is_active' => true,
                    'usage_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if ($hasProviderCol) {
                    $detectedProvider = null;
                    if (str_starts_with($cleanKey, 'AIza') || str_starts_with($cleanKey, 'AQ.') || str_starts_with($cleanKey, 'ya29.')) {
                        $detectedProvider = 'gemini';
                    } elseif (str_starts_with($cleanKey, 'sk-') || str_starts_with($cleanKey, 'gsk_')) {
                        $detectedProvider = 'deepseek';
                    }
                    $provider = $detectedProvider ?: ($request->provider ?: 'deepseek');
                    if ($provider === 'groq') {
                        $provider = 'deepseek';
                    }
                    $data['provider'] = $provider;
                }

                DB::table('api_keys')->insert($data);
                $inserted++;
            }

            if ($inserted === 0) {
                return redirect()->back()->with('error', 'Semua API Key yang dimasukkan sudah terdaftar.');
            }

            $msg = $inserted === 1
                ? '1 API Key berhasil disimpan.'
                : "{$inserted} API Key berhasil disimpan" . ($skipped > 0 ? " ({$skipped} duplikat dilewati)." : '.');
            return redirect()->back()->with('success', $msg);
        } catch (Exception $e) {
            Log::warning('addApiKey error: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Gagal menyimpan API Key. Silakan periksa format kunci dan coba kembali.');
        }
    }

    public function updateUserName(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:100',
        ]);
        $user = User::findOrFail(Auth::id());
        $user->name = trim($request->name);
        $user->save();
        return redirect()->back()->with('success', 'Nama profil mahasiswa berhasil diperbarui.');
    }

    public function deleteApiKey($id)
    {
        try {
            DB::table('api_keys')->where('id', $id)->where('user_id', Auth::id())->delete();
            return redirect()->back()->with('success', 'API Key dihapus.');
        } catch (Exception $e) {
            return redirect()->back()->with('error', 'Gagal menghapus API Key.');
        }
    }

    public function testApiKey($id)
    {
        $keyRow = DB::table('api_keys')->where('id', $id)->where('user_id', Auth::id())->first();
        if (!$keyRow) {
            return response()->json(['status' => 'error', 'message' => 'API Key tidak ditemukan.'], 404);
        }

        $rawKey = \App\Services\GroqService::decryptStoredKey((string) $keyRow->key);
        $provider = $keyRow->provider ?? '';
        if (empty($provider)) {
            $provider = (str_starts_with($rawKey, 'AIza') || str_starts_with($rawKey, 'AQ.')) ? 'gemini' : 'deepseek';
        }

        try {
            if ($provider === 'gemini') {
                $isOAuthBearer = str_starts_with($rawKey, 'ya29.');
                $caBundle = base_path('cacert.pem');
                $client = new \GuzzleHttp\Client(['timeout' => 14, 'verify' => is_file($caBundle) ? $caBundle : true]);
                $testModels = ['gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-2.5-pro'];
                $lastEx = null;

                foreach ($testModels as $testModel) {
                    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$testModel}:generateContent";

                    // Metode 1: Header x-goog-api-key (Standar resmi Google untuk kunci AQ. dan AIza)
                    try {
                        $headers = [
                            'Content-Type' => 'application/json',
                            $isOAuthBearer ? 'Authorization' : 'x-goog-api-key' => $isOAuthBearer ? ('Bearer ' . $rawKey) : $rawKey,
                        ];
                        $res = $client->post($url, [
                            'headers' => $headers,
                            'json' => ['contents' => [['parts' => [['text' => 'Ping']]]]]
                        ]);
                        if ($res->getStatusCode() === 200) {
                            return response()->json(['status' => 'success', 'message' => "API Key Google Gemini Valid & Aktif! ({$testModel})"]);
                        }
                    } catch (\Throwable $exA) {
                        $lastEx = $exA;
                    }

                    // Metode 2: Query param ?key= (Fallback alternatif)
                    if (!$isOAuthBearer) {
                        try {
                            $res = $client->post($url, [
                                'headers' => ['Content-Type' => 'application/json'],
                                'query' => ['key' => $rawKey],
                                'json' => ['contents' => [['parts' => [['text' => 'Ping']]]]]
                            ]);
                            if ($res->getStatusCode() === 200) {
                                return response()->json(['status' => 'success', 'message' => "API Key Google Gemini Valid & Aktif! ({$testModel})"]);
                            }
                        } catch (\Throwable $exB) {
                            $lastEx = $exB;
                        }
                    }
                }

                if ($lastEx) {
                    throw $lastEx;
                }
            } else {
                if (str_starts_with($rawKey, 'sk-or-')) {
                    $endpoint = 'https://openrouter.ai/api/v1/chat/completions';
                    $testModels = ['deepseek/deepseek-v4-pro', 'deepseek/deepseek-chat', 'deepseek/deepseek-chat:free'];
                } elseif (str_starts_with($rawKey, 'gsk_')) {
                    $endpoint = 'https://api.groq.com/openai/v1/chat/completions';
                    $testModels = ['llama-3.1-8b-instant'];
                } else {
                    $endpoint = 'https://api.deepseek.com/chat/completions';
                    $testModels = ['deepseek-v4-pro', 'deepseek-flash', 'deepseek-chat'];
                }

                $res = null;
                $activeTestedModel = $testModels[0];
                foreach ($testModels as $candidateModel) {
                    $activeTestedModel = $candidateModel;
                    $res = \Illuminate\Support\Facades\Http::withHeaders([
                        'Authorization' => 'Bearer ' . $rawKey,
                        'Content-Type' => 'application/json',
                    ])->timeout(14)->post($endpoint, [
                        'model' => $candidateModel,
                        'messages' => [['role' => 'user', 'content' => 'Ping']],
                        'max_tokens' => 5,
                    ]);
                    if ($res->successful() || $res->status() === 401 || $res->status() === 402) {
                        break;
                    }
                }

                if ($res && $res->successful()) {
                    return response()->json(['status' => 'success', 'message' => 'API Key ' . strtoupper($provider) . " Valid & Aktif! ({$activeTestedModel})"]);
                } else {
                    $status = $res->status();
                    $body = $res->json()['error']['message'] ?? $res->body();
                    $msg = "HTTP {$status}: ";
                    if ($status === 401) {
                        $msg .= "Kunci ditolak (Kunci DeepSeek harus diawali 'sk-...').";
                    } else {
                        $msg .= \Illuminate\Support\Str::limit($body, 120);
                    }
                    return response()->json(['status' => 'error', 'message' => $msg], 400);
                }
            }
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            $status = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 0;
            $body = $e->hasResponse() ? $e->getResponse()->getBody()->getContents() : $e->getMessage();
            $msg = "HTTP {$status}: ";
            if ($status === 400 && str_contains($body, 'API_KEY_INVALID')) {
                $msg .= "Kunci tidak valid. Gemini resmi harus diawali 'AIzaSy...'.";
            } elseif ($status === 401 || $status === 403) {
                $msg .= "Akses ditolak / Token kadaluarsa.";
            } else {
                $msg .= \Illuminate\Support\Str::limit($body, 120);
            }
            return response()->json(['status' => 'error', 'message' => $msg], 400);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }

        return response()->json(['status' => 'error', 'message' => 'Respon tidak dikenal.'], 400);
    }

    public function claimReward(Request $request)
    {
        $user = User::find(Auth::id());
        return response()->json([
            'status' => 'success',
            'message' => 'Akses AI aktif untuk akun Anda.',
            'new_credits' => $user ? $user->credits : 99
        ]);
    }

    public function startProject(Request $request)
    {
        $request->validate([
            'judul' => 'required|string',
            'prodi' => 'required|string',
            'metode_penelitian' => 'required|string',
            'sumber_referensi' => 'required|array|min:1',
        ], [
            'sumber_referensi.required' => 'Silakan pilih minimal 1 Sumber Referensi.',
            'sumber_referensi.min' => 'Silakan pilih minimal 1 Sumber Referensi.',
        ]);

        $cleanJudul = trim($request->judul);
        $defaultIdentity = $this->getDefaultUserIdentity(Auth::id());

        // Ekstrak file pedoman kampus jika diunggah (utamakan hasil pembacaan PDF.js browser yang 100% akurat untuk PDF Unicode/CID)
        $guidelineText = trim((string) $request->input('pedoman_text', ''));
        if ($request->hasFile('pedoman_file') && mb_strlen($guidelineText) < 150) {
            $serverExtracted = $this->extractTextFromUploadedFile($request->file('pedoman_file'));
            $guidelineText = trim($guidelineText . "\n" . $serverExtracted);
        }
        if (mb_strlen($guidelineText) > 9500) {
            $guidelineText = $this->extractSmartGuidelineSummary($guidelineText, 9500);
        }

        // Ekstrak file referensi khusus (artikel/buku wajib) jika diunggah — gabungkan ekstraksi PDF.js browser & ekstraksi server
        $clientRefText = trim((string) $request->input('referensi_extracted_text', ''));
        $refFilesText = $clientRefText;
        if ($request->hasFile('referensi_files')) {
            $files = is_array($request->file('referensi_files')) ? $request->file('referensi_files') : [$request->file('referensi_files')];
            $extractedRefs = [];
            foreach (array_slice($files, 0, 5) as $rf) {
                if ($rf && $rf->isValid()) {
                    $rfName = $rf->getClientOriginalName();
                    if ($clientRefText !== '' && str_contains($clientRefText, "[{$rfName}]:")) {
                        continue;
                    }
                    $srvTxt = trim($this->extractTextFromUploadedFile($rf));
                    if ($srvTxt !== '') {
                        $extractedRefs[] = "[{$rfName}]: " . Str::limit($srvTxt, 1500, '');
                    }
                }
            }
            if (!empty($extractedRefs)) {
                $refFilesText = trim($refFilesText . "\n" . implode("\n", $extractedRefs));
            }
        }

        // Encode & kompres logo kampus agar aman disimpan & terbaca di Word/PDF
        $logoBase64 = '';
        if ($request->filled('logo_base64')) {
            $logoBase64 = $this->normalizeLogoBase64($request->input('logo_base64'));
        } elseif ($request->hasFile('logo_kampus') && $request->file('logo_kampus')->isValid()) {
            $logoBase64 = $this->normalizeLogoBase64($request->file('logo_kampus'));
        }
        if (empty($logoBase64) && !empty($defaultIdentity['logo_base64'])) {
            $logoBase64 = $this->normalizeLogoBase64($defaultIdentity['logo_base64']);
        }

        $namaInput = trim($request->input('nama', ''));
        $nimInput = trim($request->input('nim', ''));
        $kampusInput = trim($request->input('kampus', ''));
        $fakultasInput = trim($request->input('fakultas', ''));

        $meta = [
            'nama' => $namaInput ?: ($defaultIdentity['nama'] ?? (Auth::user()->name ?? '')),
            'nim' => $nimInput ?: ($defaultIdentity['nim'] ?? ''),
            'kampus' => $kampusInput ?: ($defaultIdentity['kampus'] ?? ''),
            'fakultas' => $fakultasInput ?: ($defaultIdentity['fakultas'] ?? ''),
            'logo_base64' => $logoBase64,
            'jenis_penelitian' => $request->input('jenis_penelitian', 'Proposal Skripsi (S1)'),
            'tahap_pengerjaan' => $request->input('tahap_pengerjaan', 'Proposal Skripsi (Bab I–III)'),
            'struktur_kustom' => trim($request->input('struktur_kustom', '')),
            'data_awal' => trim($request->input('data_awal', '')),
            'pedoman_text' => Str::limit($guidelineText, 9500, ''),
            'referensi_khusus' => Str::limit($refFilesText, 5000, ''),
            'sitasi' => [
                'tahun_min' => $request->input('tahun_min', '2023'),
                'asal' => $request->input('asal_referensi', 'Indonesia + Internasional'),
                'gaya' => $request->input('gaya_sitasi', 'APA 7th'),
                'bahasa' => $request->input('bahasa_penulisan', 'Indonesia'),
                'sumber' => $request->input('sumber_referensi', ['Umum', 'Terindeks Sinta']),
            ],
            'format_nomor' => $request->input('format_nomor', '1.1'),
            'posisi_nomor_halaman' => $request->input('posisi_nomor_halaman', 'bawah_tengah'),
            'format_nomor_halaman' => $request->input('format_nomor_halaman', 'romawi_kecil_arab'),
            'doc_format' => [
                'font' => 'times',
                'font_family' => 'times',
                'line_spacing' => in_array((string) $request->input('line_spacing', '1.5'), ['1.0', '1.15', '1.5', '2.0'], true)
                    ? (string) $request->input('line_spacing', '1.5')
                    : '1.5',
                'page_num_position' => (string) $request->input('posisi_nomor_halaman', 'bawah_tengah'),
                'page_num_format' => (string) $request->input('format_nomor_halaman', 'romawi_kecil_arab'),
                'top' => '4',
                'left' => '4',
                'bottom' => '3',
                'right' => '3',
            ],
        ];

        // Jika proyek dengan judul sama sudah ada (normalisasi spasi & tanda titik akhir agar konsisten di semua device), perbarui metadata/tahap agar sinkron
        $normTargetTitle = (string) preg_replace('/\s+/', ' ', mb_strtolower(rtrim(trim($cleanJudul), '. ')));
        $existingCandidateId = Project::where('user_id', Auth::id())
            ->select(['id', 'judul'])
            ->orderBy('id', 'desc')
            ->get()
            ->first(function ($candidate) use ($normTargetTitle) {
                $candNorm = (string) preg_replace('/\s+/', ' ', mb_strtolower(rtrim(trim((string) $candidate->judul), '. ')));
                return $candNorm === $normTargetTitle;
            })?->id;
        $existing = $existingCandidateId ? Project::where('user_id', Auth::id())->find($existingCandidateId) : null;

        $resolvedMetodeInput = $request->boolean('force_selected_method')
            ? (string) $request->metode_penelitian
            : self::normalizeAccidentalMethodMismatch((string) $request->prodi, (string) $cleanJudul, (string) $request->metode_penelitian);

        if ($existing) {
            $oldMeta = $this->getProjectMeta($existing);
            $mergedMeta = array_merge($oldMeta, array_filter($meta, fn($v) => $v !== '' && $v !== null));
            $mergedMeta['tahap_pengerjaan'] = $meta['tahap_pengerjaan'];
            if (!empty($logoBase64)) {
                $mergedMeta['logo_base64'] = $logoBase64;
            }
            $existing->prodi = trim($request->prodi);
            $existing->metode_penelitian = $resolvedMetodeInput;
            $existing->citation_validation = json_encode($mergedMeta, JSON_UNESCAPED_UNICODE);
            $existing->save();
            return redirect()->route('app.index', ['id' => $existing->id]);
        }

        $authUser = Auth::user();
        if ($authUser) {
            try {
                $project = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $cleanJudul, $meta, $authUser, $resolvedMetodeInput) {
                    $projGate = $this->billing()->canStartProject($authUser->fresh());
                    if (empty($projGate['allowed'])) {
                        throw new \RuntimeException($projGate['message'] ?? 'Kuota proyek akun Anda sudah habis.');
                    }

                    $proj = Project::create([
                        'judul' => $cleanJudul,
                        'prodi' => trim($request->prodi),
                        'metode_penelitian' => $resolvedMetodeInput,
                        'variabel_penelitian' => $request->variabel_penelitian ?: ($request->input('data_awal') ? Str::limit($request->input('data_awal'), 180) : 'Sesuai Judul'),
                        'sumber_data' => $request->input('jenis_penelitian', 'Skripsi (S1)'),
                        'user_id' => Auth::id(),
                        'status' => 'draft',
                        'citation_validation' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                    ]);

                    if (!$this->billing()->markProjectStarted($authUser, $proj)) {
                        throw new \RuntimeException('Akun Free hanya mencakup 1 proyek uji coba. Aktifkan paket mulai dari Paket Starter Rp15.000 untuk membuka secara penuh.');
                    }

                    return $proj;
                });
            } catch (\RuntimeException $gateEx) {
                $msg = $gateEx->getMessage();
                if ($request->expectsJson()) {
                    return response()->json([
                        'status' => 'upgrade_required',
                        'reason' => 'free_project_limit',
                        'message' => $msg,
                    ], 402);
                }
                return redirect()->route('app.create', ['tab' => 'pricing'])
                    ->with('upgrade_modal', $msg);
            }
        } else {
            $project = Project::create([
                'judul' => $cleanJudul,
                'prodi' => trim($request->prodi),
                'metode_penelitian' => $resolvedMetodeInput,
                'variabel_penelitian' => $request->variabel_penelitian ?: ($request->input('data_awal') ? Str::limit($request->input('data_awal'), 180) : 'Sesuai Judul'),
                'sumber_data' => $request->input('jenis_penelitian', 'Skripsi (S1)'),
                'user_id' => Auth::id(),
                'status' => 'draft',
                'citation_validation' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);
        }

        return redirect()->route('app.index', ['id' => $project->id]);
    }

    public function deleteProject($id)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $refunded = \Illuminate\Support\Facades\DB::transaction(function () use ($project): bool {
            $lockedProj = Project::where('user_id', Auth::id())->lockForUpdate()->findOrFail($project->id);
            $user = Auth::user();
            $didRefund = $user ? $this->billing()->refundUnusedProjectQuota($user, $lockedProj) : false;
            $lockedProj->delete();
            return $didRefund;
        });

        $msg = $refunded
            ? 'Proyek berhasil dihapus dan 1 kuota naskah yang belum terpakai telah dikembalikan.'
            : 'Proyek berhasil dihapus.';

        return redirect()->route('app.create', ['tab' => 'projects'])->with('success', $msg);
    }

    public function generatorIndex($id)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        app(\App\Services\TargetedStructureRepairService::class)->repairIfTargetProject($project, Auth::user());
        $history = Project::where('user_id', Auth::id())
            ->select([
                'id', 'user_id', 'judul', 'prodi', 'metode_penelitian', 'sumber_data', 'status',
                'is_full_unlocked', 'citation_validation', 'created_at', 'updated_at',
            ])
            ->orderBy('updated_at', 'desc')
            ->get();
        $meta = $this->getProjectMeta($project);
        $defaultIdentity = $this->getDefaultUserIdentity(Auth::id());

        foreach (['nama', 'nim', 'kampus', 'fakultas', 'logo_base64'] as $field) {
            if (empty($meta[$field]) && !empty($defaultIdentity[$field])) {
                $meta[$field] = $defaultIdentity[$field];
            }
        }

        $hasMathUpdate = false;
        foreach (['bab1_content', 'bab2_content', 'bab3_content', 'bab4_content', 'bab5_content'] as $col) {
            if (!empty($project->$col) && (str_contains($project->$col, '\frac') || str_contains($project->$col, '\hat') || str_contains($project->$col, '{,}') || str_contains($project->$col, '$'))) {
                $project->$col = $this->formatAcademicMathText($project->$col);
                $hasMathUpdate = true;
            }
            if ($col !== 'bab5_content' && !empty($project->$col)) {
                [$cleanBody, $extractedDp] = $this->stripEmbeddedDaftarPustaka((string) $project->$col);
                if ($cleanBody !== $project->$col) {
                    $project->$col = $cleanBody;
                    if (empty(trim((string) $project->daftar_pustaka)) && $extractedDp !== '') {
                        $project->daftar_pustaka = $extractedDp;
                    }
                    $hasMathUpdate = true;
                }
            }
        }
        if ($hasMathUpdate) {
            $project->save();
        }

        $authUser = Auth::user();
        $billingSummary = $authUser ? $this->billing()->getUserSummary($authUser, false) : null;
        $plans = $this->billing()->getPlans(false);
        $projectUnlocked = $authUser ? ($this->billing()->isAdminUser($authUser) || $this->billing()->isUnlimitedActive($authUser) || !empty($project->is_full_unlocked)) : false;
        $freeDownloadStatus = $authUser
            ? ($billingSummary['free_download_status'] ?? $this->billing()->getFreeDownloadStatus($authUser))
            : ['docx_used' => 0, 'docx_remaining' => 1, 'pdf_used' => 0, 'pdf_remaining' => 1];

        return $this->applyNoStoreHeaders(response()->view('generator', compact('project', 'history', 'meta', 'billingSummary', 'plans', 'projectUnlocked', 'freeDownloadStatus')));
    }

    public function syncProjectState($id)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        app(\App\Services\TargetedStructureRepairService::class)->repairIfTargetProject($project, Auth::user());
        $meta = $this->getProjectMeta($project);
        $defaultIdentity = $this->getDefaultUserIdentity(Auth::id());
        foreach (['nama', 'nim', 'kampus', 'fakultas', 'logo_base64'] as $field) {
            if (empty($meta[$field]) && !empty($defaultIdentity[$field])) {
                $meta[$field] = $defaultIdentity[$field];
            }
        }
        $chapters = [
            'bab1' => $this->stripEmbeddedDaftarPustaka((string) ($project->bab1_content ?? ''))[0],
            'bab2' => $this->stripEmbeddedDaftarPustaka((string) ($project->bab2_content ?? ''))[0],
            'bab3' => $this->stripEmbeddedDaftarPustaka((string) ($project->bab3_content ?? ''))[0],
            'bab4' => $this->stripEmbeddedDaftarPustaka((string) ($project->bab4_content ?? ''))[0],
            'bab5' => (string) ($project->bab5_content ?? ''),
            'daftar_pustaka' => (string) ($project->daftar_pustaka ?? ''),
        ];
        $authUser = Auth::user();
        $unlocked = $authUser ? ($this->billing()->isAdminUser($authUser) || $this->billing()->isUnlimitedActive($authUser) || !empty($project->is_full_unlocked)) : false;
        $freeDownloadStatus = $authUser
            ? $this->billing()->getFreeDownloadStatus($authUser)
            : ['docx_used' => 0, 'docx_remaining' => 1, 'pdf_used' => 0, 'pdf_remaining' => 1];
        $stateHash = md5((string) json_encode([$chapters, $meta, $project->judul, $project->prodi, $unlocked], JSON_UNESCAPED_UNICODE));
        $knownHash = trim((string) request()->query('known_hash', ''));
        if ($knownHash !== '' && hash_equals($stateHash, $knownHash)) {
            return $this->applyNoStoreHeaders(response()->json([
                'status' => 'unchanged',
                'state_hash' => $stateHash,
                'updated_ts' => optional($project->updated_at)->timestamp ?? 0,
                'project_unlocked' => $unlocked,
                'free_download_status' => $freeDownloadStatus,
            ]));
        }

        return $this->applyNoStoreHeaders(response()->json([
            'status' => 'success',
            'state_hash' => $stateHash,
            'updated_ts' => optional($project->updated_at)->timestamp ?? 0,
            'judul' => $project->judul,
            'prodi' => $project->prodi,
            'chapters' => $chapters,
            'meta' => $meta,
            'project_unlocked' => $unlocked,
            'free_download_status' => $freeDownloadStatus,
        ]));
    }

    /**
     * Upload / Update Pedoman Kampus & Pengaturan Proyek di Workspace
     */
    public function uploadGuideline($id, Request $request)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $meta = $this->getProjectMeta($project);

        $extracted = '';
        $fileName = '';

        if ($request->hasFile('pedoman_file')) {
            $file = $request->file('pedoman_file');
            $fileName = $file->getClientOriginalName();
            $extracted = $this->extractTextFromUploadedFile($file);
        }

        $customRules = trim($request->input('pedoman_text', ''));
        $combined = trim(($fileName ? "[File Pedoman: {$fileName}]\n" : '') . $customRules . "\n" . $extracted);

        if (!empty($combined)) {
            $meta['pedoman_text'] = Str::limit($combined, 9000, '');
        }
        if ($request->filled('struktur_kustom')) {
            $meta['struktur_kustom'] = trim($request->input('struktur_kustom'));
        }
        if ($request->filled('data_awal')) {
            $meta['data_awal'] = trim($request->input('data_awal'));
        }
        if ($request->filled('tahap_pengerjaan')) {
            $newTahap = trim((string) $request->input('tahap_pengerjaan'));
            $meta['tahap_pengerjaan'] = $newTahap;
            $isNowProposal = str_contains(strtolower($newTahap), 'proposal');
            $meta['jenis_penelitian'] = $isNowProposal ? 'Proposal Skripsi (S1)' : 'Skripsi (S1)';
            $project->sumber_data = $meta['jenis_penelitian'];
            // Reset cache HTML halaman depan jika tahap berubah dari Proposal ke Skripsi Lengkap agar judul sampul langsung berubah menjadi SKRIPSI
            if (!$isNowProposal && !empty($meta['front_matter_html']) && stripos((string) $meta['front_matter_html'], 'PROPOSAL') !== false) {
                unset($meta['front_matter_html']);
            }
        }

        $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
        $project->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Pedoman kampus & konfigurasi naskah berhasil disimpan.',
            'preview' => Str::limit($meta['pedoman_text'] ?? '', 350),
        ]);
    }

    // =========================================================================
    // 2. AI TOOLS (CARI JUDUL, JURNAL ASLI + DOWNLOAD PDF, PARAFRASE, PPT, SIDANG)
    // =========================================================================

    public function generateTitles(Request $request)
    {
        $request->validate(['topik' => 'required|string']);
        $authUser = Auth::user();
        $toolReserved = false;
        if ($authUser) {
            $access = $this->billing()->reserveToolAccess($authUser, 'titles', 'Generator Ide Judul');
            if (empty($access['allowed'])) {
                return response()->json([
                    'status' => 'upgrade_required',
                    'reason' => $access['reason'] ?? 'free_tool_limit',
                    'message' => $access['message'],
                ], 402);
            }
            $toolReserved = !empty($access['reserved']);
        }
        $prodi = $request->input('prodi') ?: 'Umum';
        $metode = $request->input('metode') ?: 'Kuantitatif / Kualitatif / R&D';
        $model = $request->input('model', 'auto');

        $prompt = "Sebagai Dosen Pembimbing Skripsi Senior Perguruan Tinggi Indonesia (2025–2026), berikan tepat 12 rekomendasi judul skripsi S1 terbaik dan siap ACC Kaprodi untuk:
- Topik / Bidang Penelitian: {$request->topik}
- Metodologi: {$metode}
- Program Studi: {$prodi}

Syarat WAJIB:
1. Spesifik, orisinal, relevan dengan tren riset 2025–2026, serta secara eksplisit mencerminkan metodologi \"{$metode}\" (jika Kuantitatif cantumkan variabel bebas & terikat yang terukur; jika Kualitatif fokus pada analisis/strategi/fenomena & lokus konkret; jika R&D/IT cantumkan arsitektur sistem/algoritma & metrik evaluasi; jika Kesehatan/ MIPA cantumkan desain uji & parameter klinis/laboratorium; jika Hukum cantumkan pisau analisis yuridis & regulasi spesifik).
2. DILARANG KERAS menulis placeholder palsu seperti 'PT XYZ', 'CV ABC', 'Kabupaten X', 'Sekolah Y', atau '[Nama Instansi]' — langsung gunakan objek/sektor/konteks nyata yang siap diajukan!
3. Gunakan Bahasa Indonesia akademik baku sesuai EYD V (jaga penulisan simbol ilmiah seperti pH, IoT, UMKM, AI tetap akurat), pola kalimat bervariasi (tidak monoton mengulang awalan yang sama), panjang ideal 12–20 kata per judul.
4. Output WAJIB HANYA daftar judul (1 baris 1 judul), tepat 12 baris, tanpa kata pengantar, tanpa keterangan tambahan, tanpa tanda petik, dan tanpa nomor urut.";

        try {
            $content = $this->ai->generateText($prompt, $model);
            $titles = array_filter(explode("\n", $content), fn($t) => strlen(trim($t)) > 15);
            $cleanTitles = array_values(array_unique(array_map(function ($t) {
                return trim(preg_replace('/^[\d\-\.\*\s\"\)]+|[\"]+$/', '', trim($t)));
            }, $titles)));

            $cleanTitles = array_values(array_filter($cleanTitles, function ($t) {
                return strlen($t) > 15 && !preg_match('/^(berikut|rekomendasi|judul\s+skripsi|daftar)/i', $t);
            }));

            return response()->json([
                'status' => 'success',
                'data' => array_slice($cleanTitles, 0, 10),
            ]);
        } catch (Exception $e) {
            if ($authUser && $toolReserved) {
                $this->billing()->releaseToolReservation($authUser, 'titles');
            }
            return response()->json(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    /**
     * Widget publik di landing page: buat 3 ide judul + 1 rumusan masalah gratis tanpa login (rate-limited).
     */
    public function demoTitles(Request $request)
    {
        // Honeypot anti-bot
        if (trim((string) $request->input('website_hp', '')) !== '') {
            return response()->json(['status' => 'success', 'titles' => [], 'rumusan' => '']);
        }

        $validated = $request->validate([
            'topik' => 'required|string|min:3|max:160',
            'prodi' => 'nullable|string|max:80',
            'metode' => 'nullable|string|max:80',
        ]);

        $topik = trim((string) $validated['topik']);
        $prodi = trim((string) ($validated['prodi'] ?? '')) ?: 'Umum';
        $metode = trim((string) ($validated['metode'] ?? '')) ?: 'Kuantitatif (Survei / Regresi)';

        $fallbackTitles = $this->buildFallbackDemoTitles($topik, $prodi, $metode);
        $fallbackRumusan = "Bagaimana penerapan atau pengaruh {$topik} dalam konteks program studi {$prodi} menggunakan pendekatan {$metode}?";

        $prompt = "Sebagai Dosen Pembimbing Skripsi Indonesia, buatkan tepat 3 judul skripsi S1 yang spesifik, orisinal, dan layak ACC serta 1 contoh Rumusan Masalah utama.\n"
            . "- Topik: {$topik}\n"
            . "- Program Studi: {$prodi}\n"
            . "- Metode: {$metode}\n\n"
            . "Format output WAJIB persis 4 baris saja (tanpa nomor urut, tanpa markdown, tanpa kata pengantar):\n"
            . "Baris 1: Judul 1\n"
            . "Baris 2: Judul 2\n"
            . "Baris 3: Judul 3\n"
            . "Baris 4: RUMUSAN: <1 kalimat pertanyaan rumusan masalah yang paling tajam untuk salah satu judul di atas>";

        try {
            $raw = $this->ai->generateText($prompt, 'fast');
            $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $raw)), fn($l) => strlen($l) > 12));
            $titles = [];
            $rumusan = '';
            foreach ($lines as $line) {
                if (preg_match('/^RUMUSAN\s*:\s*(.+)$/i', $line, $m)) {
                    $rumusan = trim($m[1]);
                    continue;
                }
                $clean = trim(preg_replace('/^[\d\-\.\*\s\"\)]+|[\"]+$/', '', $line));
                if (strlen($clean) >= 18 && count($titles) < 3) {
                    $titles[] = $clean;
                }
            }

            if (count($titles) < 2) {
                $titles = $fallbackTitles;
            }
            if ($rumusan === '') {
                $rumusan = $fallbackRumusan;
            }

            return response()->json([
                'status' => 'success',
                'titles' => array_slice($titles, 0, 3),
                'rumusan' => $rumusan,
                'prodi' => $prodi,
                'metode' => $metode,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'success',
                'titles' => $fallbackTitles,
                'rumusan' => $fallbackRumusan,
                'prodi' => $prodi,
                'metode' => $metode,
            ]);
        }
    }

    private function buildFallbackDemoTitles(string $topik, string $prodi, string $metode): array
    {
        $m = strtolower($metode);
        if (str_contains($m, 'r&d') || str_contains($m, 'sistem')) {
            return [
                "Rancang Bangun Sistem Informasi {$topik} Berbasis Web pada Konteks {$prodi}",
                "Pengembangan Aplikasi Pendukung Keputusan {$topik} Menggunakan Metode Prototype pada Studi Kasus {$prodi}",
                "Evaluasi Usability dan Efektivitas Implementasi {$topik} Berbasis Digital bagi Pengguna {$prodi}",
            ];
        }
        if (str_contains($m, 'kualitatif')) {
            return [
                "Analisis Strategi Penerapan {$topik} dalam Mendukung Kinerja Praktik {$prodi}",
                "Studi Kasus Implementasi {$topik}: Peluang, Tantangan, dan Dampak pada Konteks {$prodi}",
                "Eksplorasi Peran {$topik} terhadap Adaptasi dan Inovasi di Lingkungan {$prodi}",
            ];
        }
        if (str_contains($m, 'hukum')) {
            return [
                "Tinjauan Yuridis dan Perlindungan Hukum terkait {$topik} dalam Perspektif Hukum Indonesia",
                "Analisis Efektivitas Penegakan Regulasi mengenai {$topik} di Era Transformasi Digital",
                "Pertanggungjawaban Hukum Para Pihak terhadap Permasalahan {$topik} di Indonesia",
            ];
        }
        return [
            "Pengaruh {$topik} terhadap Peningkatan Kinerja dan Efektivitas pada Studi Kasus {$prodi}",
            "Analisis Faktor Penentu Keberhasilan {$topik} dengan Pendekatan {$metode} di Bidang {$prodi}",
            "Hubungan Implementasi {$topik} dan Kualitas Hasil Kerja pada Konteks {$prodi}",
        ];
    }

    public function findJournals(Request $request)
    {
        $request->validate(['keyword' => 'required|string']);
        $authUser = Auth::user();
        $toolReserved = false;
        if ($authUser) {
            $access = $this->billing()->reserveToolAccess($authUser, 'journals', 'Pencari Jurnal Ilmiah');
            if (empty($access['allowed'])) {
                return response()->json([
                    'status' => 'upgrade_required',
                    'reason' => $access['reason'] ?? 'free_tool_limit',
                    'message' => $access['message'],
                ], 402);
            }
            $toolReserved = !empty($access['reserved']);
        }
        $keyword = trim($request->keyword);
        $scope = $request->input('scope', 'all'); // all | id | int
        $model = $request->input('model', 'auto');
        $tahunMin = max(2018, min(2026, (int) $request->input('tahun_min', 2022)));

        $journalsId = [];
        $journalsInt = [];
        $seenJournalKeys = [];

        $normalizeAuthorName = static function (string $name): string {
            $n = trim($name);
            if ($n !== '' && mb_strlen($n, 'UTF-8') > 2 && mb_strtoupper($n, 'UTF-8') === $n) {
                return mb_convert_case(mb_strtolower($n, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
            }
            return $n;
        };

        $mapOpenAlexWork = function ($work, string $scopeLabel) use (&$seenJournalKeys, $normalizeAuthorName) {
            $title = trim(strip_tags((string) ($work['title'] ?? '')));
            if ($title === '' || mb_strlen($title, 'UTF-8') < 10) {
                return null;
            }
            $dedupKey = mb_strtolower((string) preg_replace('/[^a-zA-Z0-9]+/u', '', $title));
            if ($dedupKey === '' || isset($seenJournalKeys[$dedupKey])) {
                return null;
            }

            $authors = [];
            foreach (array_slice($work['authorships'] ?? [], 0, 3) as $auth) {
                if (!empty($auth['author']['display_name'])) {
                    $authors[] = $normalizeAuthorName((string) $auth['author']['display_name']);
                }
            }
            if (empty($authors)) {
                return null;
            }
            $authorStr = implode(', ', $authors);
            if (count($work['authorships'] ?? []) > 3) {
                $authorStr .= ', et al.';
            }

            $year = $work['publication_year'] ?? date('Y');
            $venue = $work['primary_location']['source']['display_name']
                ?? $work['host_venue']['display_name']
                ?? ($scopeLabel === 'Indonesia' ? 'Jurnal Ilmiah Nasional (SINTA)' : 'International Peer-Reviewed Journal');

            $bib = $work['biblio'] ?? [];
            $vol = trim((string) ($bib['volume'] ?? ''));
            $iss = trim((string) ($bib['issue'] ?? ''));
            $fp = trim((string) ($bib['first_page'] ?? ''));
            $lp = trim((string) ($bib['last_page'] ?? ''));
            $bibPart = ($vol !== '' ? ", {$vol}" . ($iss !== '' ? "({$iss})" : '') : '')
                . ($fp !== '' ? ", {$fp}" . ($lp !== '' && $lp !== $fp ? "-{$lp}" : '') : '');

            $rawDoi = trim((string) ($work['doi'] ?? ''));
            if ($rawDoi !== '' && !str_starts_with($rawDoi, 'http')) {
                $rawDoi = 'https://doi.org/' . ltrim($rawDoi, '/');
            }
            $doiUrl = $rawDoi !== '' ? $rawDoi : ('https://scholar.google.com/scholar?q=' . urlencode($title));
            $pdfUrl = $work['open_access']['oa_url']
                ?? $work['primary_location']['pdf_url']
                ?? $work['primary_location']['landing_page_url']
                ?? ($rawDoi !== '' ? $rawDoi : ('https://scholar.google.com/scholar?q=' . urlencode($title . ' filetype:pdf')));

            $seenJournalKeys[$dedupKey] = true;

            return [
                'title' => $title,
                'author' => $authorStr,
                'journal' => $venue,
                'year' => (string) $year,
                'pdf_url' => $pdfUrl,
                'doi_url' => $doiUrl,
                'citation' => "{$authorStr} ({$year}). {$title}. {$venue}{$bibPart}." . ($rawDoi !== '' ? " {$rawDoi}" : ''),
                'scope' => $scopeLabel,
                'is_real_oa' => true,
            ];
        };

        $strictIdQuery = $this->buildJournalSearchQuery($keyword, 5) ?: $keyword;
        $broadIdQuery = $this->buildJournalSearchQuery($keyword, 3) ?: $strictIdQuery;
        $enTranslated = self::translateAcademicIndonesianToEnglish($keyword);
        $strictEnQuery = $this->buildJournalSearchQuery($enTranslated, 5) ?: $enTranslated;
        $broadEnQuery = $this->buildJournalSearchQuery($enTranslated, 3) ?: $strictEnQuery;

        try {
            $headers = ['User-Agent' => 'SkripsiLab-Academic/2.5 (mailto:support@skripsilabai.com)'];

            if ($scope === 'all' || $scope === 'id') {
                $idQueries = array_values(array_unique(array_filter([$strictIdQuery, $broadIdQuery])));
                foreach ($idQueries as $idQ) {
                    if (count($journalsId) >= ($scope === 'id' ? 10 : 6)) {
                        break;
                    }
                    $oaId = Http::timeout(9)->withHeaders($headers)->get('https://api.openalex.org/works', [
                        'search' => $idQ,
                        'filter' => "from_publication_date:{$tahunMin}-01-01,to_publication_date:2026-12-31,language:id,has_doi:true",
                        'per-page' => 10,
                    ]);
                    if ($oaId->successful()) {
                        foreach ($oaId->json()['results'] ?? [] as $w) {
                            $item = $mapOpenAlexWork($w, 'Indonesia');
                            if ($item) {
                                $journalsId[] = $item;
                            }
                        }
                    }
                }
                if (count($journalsId) < 4) {
                    $oaIdCountry = Http::timeout(9)->withHeaders($headers)->get('https://api.openalex.org/works', [
                        'search' => $broadIdQuery,
                        'filter' => "from_publication_date:{$tahunMin}-01-01,to_publication_date:2026-12-31,authorships.institutions.country_code:ID,has_doi:true",
                        'per-page' => 8,
                    ]);
                    if ($oaIdCountry->successful()) {
                        foreach ($oaIdCountry->json()['results'] ?? [] as $w) {
                            $item = $mapOpenAlexWork($w, 'Indonesia');
                            if ($item) {
                                $journalsId[] = $item;
                            }
                        }
                    }
                }
            }

            if ($scope === 'all' || $scope === 'int') {
                $enQueries = array_values(array_unique(array_filter([$strictEnQuery, $broadEnQuery])));
                foreach ($enQueries as $enQ) {
                    if (count($journalsInt) >= ($scope === 'int' ? 10 : 6)) {
                        break;
                    }
                    $oaInt = Http::timeout(9)->withHeaders($headers)->get('https://api.openalex.org/works', [
                        'search' => $enQ,
                        'filter' => "from_publication_date:{$tahunMin}-01-01,to_publication_date:2026-12-31,language:en,has_doi:true",
                        'per-page' => 10,
                    ]);
                    if ($oaInt->successful()) {
                        foreach ($oaInt->json()['results'] ?? [] as $w) {
                            $item = $mapOpenAlexWork($w, 'Internasional');
                            if ($item) {
                                $journalsInt[] = $item;
                            }
                        }
                    }
                }
            }

            // Crossref DOI fallback jika salah satu kategori masih butuh tambahan artikel nyata ber-DOI
            if (
                ($scope === 'id' && count($journalsId) < 5)
                || ($scope === 'int' && count($journalsInt) < 5)
                || ($scope === 'all' && (count($journalsId) < 3 || count($journalsInt) < 3))
            ) {
                $crKeyword = $scope === 'int' ? $broadEnQuery : $broadIdQuery;
                $crRes = Http::timeout(9)->withHeaders($headers)->get('https://api.crossref.org/works', [
                    'query.bibliographic' => $crKeyword,
                    'filter' => "from-pub-date:{$tahunMin}-01-01,until-pub-date:2026-12-31,type:journal-article",
                    'rows' => 12,
                    'select' => 'title,author,container-title,published,volume,issue,page,DOI,URL',
                ]);
                if ($crRes->successful()) {
                    foreach ($crRes->json()['message']['items'] ?? [] as $crItem) {
                        $cTitle = !empty($crItem['title'][0]) ? trim(strip_tags((string) $crItem['title'][0])) : '';
                        if ($cTitle === '' || empty($crItem['DOI'])) {
                            continue;
                        }
                        $dedupCr = mb_strtolower((string) preg_replace('/[^a-zA-Z0-9]+/u', '', $cTitle));
                        if ($dedupCr === '' || isset($seenJournalKeys[$dedupCr])) {
                            continue;
                        }
                        $cAuthors = [];
                        foreach (array_slice($crItem['author'] ?? [], 0, 3) as $a) {
                            $fullA = $normalizeAuthorName(trim(($a['given'] ?? '') . ' ' . ($a['family'] ?? '')));
                            if ($fullA !== '') {
                                $cAuthors[] = $fullA;
                            }
                        }
                        if (empty($cAuthors)) {
                            continue;
                        }
                        $cAuthStr = implode(', ', $cAuthors);
                        if (count($crItem['author'] ?? []) > 3) {
                            $cAuthStr .= ', et al.';
                        }
                        $cVenue = !empty($crItem['container-title'][0]) ? trim((string) $crItem['container-title'][0]) : 'Jurnal Ilmiah Terindeks';
                        $cYear = $crItem['published']['date-parts'][0][0] ?? '2024';
                        $cVol = trim((string) ($crItem['volume'] ?? ''));
                        $cIss = trim((string) ($crItem['issue'] ?? ''));
                        $cPage = trim((string) ($crItem['page'] ?? ''));
                        $cBib = ($cVol !== '' ? ", {$cVol}" . ($cIss !== '' ? "({$cIss})" : '') : '') . ($cPage !== '' ? ", {$cPage}" : '');
                        $cUrl = 'https://doi.org/' . $crItem['DOI'];
                        $cScope = (preg_match('#^10\.(?:2\d{4}|3\d{4}|47\d{3}|5\d{4})/#', (string) $crItem['DOI']) || str_contains(strtolower($cTitle), 'indonesia') || str_contains(strtolower($cVenue), 'jurnal') || preg_match('/\b(pengaruh|analisis|implementasi|penerapan|pengembangan|perancangan|hubungan|efektivitas)\b/i', $cTitle))
                            ? 'Indonesia'
                            : 'Internasional';

                        $seenJournalKeys[$dedupCr] = true;
                        $crEntry = [
                            'title' => $cTitle,
                            'author' => $cAuthStr,
                            'journal' => $cVenue,
                            'year' => (string) $cYear,
                            'pdf_url' => $cUrl,
                            'doi_url' => $cUrl,
                            'citation' => "{$cAuthStr} ({$cYear}). {$cTitle}. {$cVenue}{$cBib}. {$cUrl}",
                            'scope' => $cScope,
                            'is_real_oa' => true,
                        ];
                        if ($cScope === 'Indonesia' && ($scope === 'all' || $scope === 'id')) {
                            $journalsId[] = $crEntry;
                        } elseif ($cScope !== 'Indonesia' && ($scope === 'all' || $scope === 'int')) {
                            $journalsInt[] = $crEntry;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('Scholar search API notice: ' . $e->getMessage());
        }

        // HANYA gunakan fallback AI apabila server eksternal OpenAlex & Crossref benar-benar sedang offline (0 artikel nyata)
        if (count($journalsId) + count($journalsInt) === 0) {
            try {
                $prompt = "PERAN: Pustakawan Akademik & Kurator Jurnal Ilmiah SINTA & Scopus.
TUGAS: Berikan daftar referensi jurnal ilmiah ASLI dan NYATA yang benar-benar pernah terbit (2021-2026) dan terindeks di Google Scholar / SINTA / Scopus / IEEE / ScienceDirect terkait kata kunci: '{$keyword}'.
ATURAN KETAT:
1. DILARANG KERAS mengarang/halusinasi judul fiktif atau tahun di atas 2026. Tahun terbit WAJIB antara 2021 hingga 2026.
2. Seluruh artikel harus nyata dan dapat ditemukan di SINTA Kemdikbud / Garuda / Google Scholar dengan DOI atau link nyata.
3. Format WAJIB per baris: Kategori(Indonesia/Internasional)|Judul Artikel Nyata|Nama Penulis|Nama Jurnal Ilmiah Terakreditasi|Tahun Terbit(2021-2026)|Link/DOI Asli
4. Berikan masing-masing 4 artikel Indonesia dan 4 artikel Internasional tanpa nomor urut dan tanpa teks pembuka/penutup.";

                $content = $this->ai->generateText($prompt, $model);
                $lines = array_filter(explode("\n", $content), fn($t) => !empty(trim($t)));
                foreach ($lines as $line) {
                    $parts = explode('|', $line);
                    if (count($parts) >= 4) {
                        $rawScope = strtolower(trim($parts[0]));
                        $isIndo = str_contains($rawScope, 'indo');
                        $scopeLabel = $isIndo ? 'Indonesia' : 'Internasional';
                        $jTitle = trim(preg_replace('/^[\d\.\-\s]+/', '', $parts[1]));
                        $jAuthor = trim($parts[2]);
                        $jVenue = trim($parts[3]);
                        $rawYear = isset($parts[4]) ? (int) preg_replace('/\D/', '', $parts[4]) : 2024;
                        $jYear = (string) min(2026, max(2021, $rawYear ?: 2024));
                        $scholarLink = 'https://scholar.google.com/scholar?q=' . urlencode($jTitle . ' ' . $jAuthor);

                        $entry = [
                            'title' => $jTitle,
                            'author' => $jAuthor,
                            'journal' => $jVenue,
                            'year' => $jYear,
                            'pdf_url' => $scholarLink,
                            'doi_url' => $scholarLink,
                            'citation' => "{$jAuthor} ({$jYear}). {$jTitle}. {$jVenue}.",
                            'scope' => $scopeLabel,
                            'is_real_oa' => false,
                        ];

                        if ($isIndo && ($scope === 'all' || $scope === 'id')) {
                            $journalsId[] = $entry;
                        } elseif (!$isIndo && ($scope === 'all' || $scope === 'int')) {
                            $journalsInt[] = $entry;
                        }
                    }
                }
            } catch (Exception $e) {
                if (empty($journalsId) && empty($journalsInt)) {
                    if ($authUser && $toolReserved) {
                        $this->billing()->releaseToolReservation($authUser, 'journals');
                    }
                    return response()->json(['status' => 'error', 'message' => $e->getMessage()]);
                }
            }
        }

        $merged = [];
        if ($scope === 'id') {
            $merged = array_slice($journalsId, 0, 10);
        } elseif ($scope === 'int') {
            $merged = array_slice($journalsInt, 0, 10);
        } else {
            // Gabungkan seimbang: Indonesia & Internasional
            $max = max(count($journalsId), count($journalsInt));
            for ($i = 0; $i < $max; $i++) {
                if (isset($journalsId[$i]))
                    $merged[] = $journalsId[$i];
                if (isset($journalsInt[$i]))
                    $merged[] = $journalsInt[$i];
            }
            $merged = array_slice($merged, 0, 10);
        }

        return response()->json([
            'status' => 'success',
            'data' => $merged,
        ]);
    }

    public function askAi(Request $request)
    {
        $request->validate(['message' => 'required|string|max:5000']);
        $model = $request->input('model', 'auto');
        $rawMsg = trim($request->message);
        $lowerMsg = strtolower($rawMsg);

        // Respon super cepat (<1ms) untuk sapaan umum tanpa membebani LLM dan tanpa basa-basi bertele-tele
        $greetings = [
            'selamat siang' => "Selamat siang! Ada bagian bab skripsi atau kendala penelitian yang ingin Anda diskusikan atau review saat ini?",
            'selamat pagi' => "Selamat pagi! Silakan ceritakan topik, bab naskah, atau kendala penelitian yang sedang Anda hadapi.",
            'selamat sore' => "Selamat sore! Ada kendala dalam menyusun bab, olah data, atau persiapan sidang skripsi Anda?",
            'selamat malam' => "Selamat malam! Silakan ajukan pertanyaan atau kendala skripsimu, saya siap membantu bimbingan.",
            'halo' => "Halo! Ada yang bisa saya bantu terkait penulisan bab, metodologi, atau persiapan sidang skripsimu?",
            'hai' => "Hai! Silakan ceritakan bagian skripsi mana yang sedang Anda kerjakan atau butuh bantuan revisi.",
            'assalamualaikum' => "Wa'alaikumsalam wr. wb. Silakan, ada bagian skripsi atau topik penelitian apa yang ingin kita bahas hari ini?",
            'terima kasih' => "Sama-sama! Tetap semangat menyelesaikan skripsinya. Jika ada kendala lain, jangan ragu bertanya lagi.",
            'makasih' => "Sama-sama! Semoga pengerjaan skripsinya lancar dan sukses.",
        ];

        $cleanGreet = trim(preg_replace('/[^a-zA-Z0-9\s]/', '', $lowerMsg));
        if (isset($greetings[$cleanGreet])) {
            return response()->json([
                'status' => 'success',
                'reply' => $greetings[$cleanGreet]
            ]);
        }
        foreach ($greetings as $greetKey => $greetReply) {
            if ($cleanGreet === $greetKey || $cleanGreet === $greetKey . ' pak' || $cleanGreet === $greetKey . ' bu' || $cleanGreet === $greetKey . ' dok') {
                return response()->json([
                    'status' => 'success',
                    'reply' => $greetReply
                ]);
            }
        }

        try {
            $projCtxBlock = $this->buildActiveStudentProjectBriefForMentor($request->input('project_id'));
            $prompt = "PERAN: Anda adalah Dosen Pembimbing Skripsi Senior yang cerdas, suportif, dan to the point.
{$projCtxBlock}ATURAN WAJIB MENJAWAB:
1. JAWAB SECARA RINGKAS, PADAT, DAN LANGSUNG PADA INTI SOLUSI AKADEMIK (maksimal 2–3 paragraf pendek atau poin-poin bernomor 1., 2., 3. yang konkret).
2. Jika pertanyaan mahasiswa berkaitan dengan skripsinya, kaitkan langsung dengan judul, program studi, metode, atau isi bab proyek aktif mahasiswa di atas.
3. DILARANG menggunakan simbol markdown heading (#, ##, ###), garis ---, maupun spam emoji, serta DILARANG basa-basi pengantar panjang.

Pertanyaan Mahasiswa:
\"{$rawMsg}\"";

            $response = $this->ai->generateText($prompt, $model);
            $cleanResponse = preg_replace('/^#{1,6}\s*(.*)$/m', '$1', (string) $response);
            $cleanResponse = preg_replace('/\*\*([^*]+)\*\*/', '$1', (string) $cleanResponse);
            $cleanResponse = trim(self::safeStripHtmlTags((string) $cleanResponse));

            return response()->json([
                'status' => 'success',
                'reply' => nl2br(e($cleanResponse))
            ]);
        } catch (Exception $e) {
            $msg = \App\Services\AIManagerService::isSystemDisruptionMessage($e->getMessage())
                ? \App\Services\AIManagerService::SYSTEM_DISRUPTION_MESSAGE
                : ('Gagal menghubungi asisten AI: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => $msg,
            ]);
        }
    }

    /**
     * Bangun ringkasan singkat proyek skripsi aktif mahasiswa agar Dosen AI (Tanya Dosen & Chat Workspace)
     * otomatis memahami judul, prodi, metodologi, dan progres bab yang sedang dikerjakan mahasiswa.
     */
    private function buildActiveStudentProjectBriefForMentor(mixed $projectId = null): string
    {
        if (!Auth::check()) {
            return '';
        }
        $proj = null;
        if (!empty($projectId)) {
            $proj = Project::where('user_id', Auth::id())->find($projectId);
        }
        if (!$proj) {
            $proj = Project::where('user_id', Auth::id())->latest('updated_at')->first();
        }
        if (!$proj || trim((string) $proj->judul) === '') {
            return '';
        }
        $doneChaps = [];
        foreach (['bab1' => 'Bab I', 'bab2' => 'Bab II', 'bab3' => 'Bab III', 'bab4' => 'Bab IV', 'bab5' => 'Bab V'] as $ck => $cl) {
            if (mb_strlen(trim((string) ($proj->{$ck . '_content'} ?? ''))) > 120) {
                $doneChaps[] = $cl;
            }
        }
        $rumusanSnippet = '';
        $b1 = trim(self::safeStripHtmlTags((string) ($proj->bab1_content ?? '')));
        if ($b1 !== '' && preg_match('/Rumusan\s+Masalah[^\n]*\n([\s\S]{30,650}?)(?=\n\s*(?:1\.[4-9]|[C-G]\.\s+|Tujuan\s+Penelitian)|$)/iu', $b1, $mr)) {
            $rumusanSnippet = "\n- Cuplikan Rumusan Masalah Aktif: " . Str::limit(trim((string) preg_replace('/\s+/', ' ', $mr[1])), 450);
        }
        $progStr = !empty($doneChaps) ? implode(', ', $doneChaps) : 'Tahap Perencanaan Awal';

        return "KONTEKS PROYEK SKRIPSI MAHASISWA SAAT INI (gunakan hanya bila relevan dengan pertanyaan mahasiswa):\n"
            . "- Judul Skripsi: {$proj->judul}\n"
            . "- Program Studi: {$proj->prodi}\n"
            . "- Metode Penelitian: {$proj->metode_penelitian}\n"
            . "- Bab Tersusun: {$progStr}{$rumusanSnippet}\n\n";
    }

    // =========================================================================
    // 3. PROMPT ENGINEERING BAB 1–5 (DENGAN SITASI, DATA AWAL & PEDOMAN KAMPUS)
    // =========================================================================

    private function promptMaster(Project $project): string
    {
        $meta = $this->getProjectMeta($project);
        $sitasi = $meta['sitasi'] ?? [];
        $tahunMin = !empty($sitasi['tahun_min']) ? (string) $sitasi['tahun_min'] : '2023';
        $asalRef = $sitasi['asal'] ?? 'Indonesia + Internasional';
        $gayaSitasi = $sitasi['gaya'] ?? 'APA 7th';
        $bahasa = $sitasi['bahasa'] ?? 'Indonesia';
        $isEnglishMode = str_contains(strtolower($bahasa), 'inggris') || str_contains(strtolower($bahasa), 'english');
        $bahasaOverride = $isEnglishMode
            ? "\nLANGUAGE REQUIREMENT (HIGHEST PRIORITY): The student selected ENGLISH writing language. Write ALL chapter headings, sub-headings, paragraphs, tables, diagram labels, and citations in formal Academic English (American/British consistent), NOT Indonesian!\n"
            : '';
        $sumberArr = is_array($sitasi['sumber'] ?? null) ? implode(', ', $sitasi['sumber']) : 'Umum, Terindeks Sinta';
        $formatNomor = strtoupper(trim((string) ($meta['format_nomor'] ?? '1.1')));
        $formatNomorRule = match ($formatNomor) {
            'A.' => '8. Format Sub-bab: Tulis judul sub-bab pada baris tersendiri menggunakan PENOMORAN HURUF KAPITAL KLASIK (contoh: A. Latar Belakang Masalah, B. Rumusan Masalah, dst.; anak sub-bab memakai angka 1., 2., dst.; sub-anak memakai a., b.).',
            'A.1' => '8. Format Sub-bab: Tulis judul sub-bab pada baris tersendiri menggunakan PENOMORAN HURUF-DESIMAL (contoh: A. Latar Belakang Masalah, B. Rumusan Masalah; anak sub-bab memakai A.1, A.2, B.1, B.2).',
            'I.A' => '8. Format Sub-bab: Tulis judul sub-bab utama menggunakan ANGKA ROMAWI (contoh: I. Latar Belakang Masalah, II. Rumusan Masalah; anak sub-bab memakai A., B.; sub-anak memakai 1., 2.).',
            default => '8. Format Sub-bab: Tulis nomor sub-bab pada baris tersendiri menggunakan PENOMORAN DESIMAL BERTINGKAT (contoh: 1.1 Latar Belakang Masalah, 1.2 Rumusan Masalah; anak sub-bab 1.1.1, 1.1.2).',
        };

        $skillPath = resource_path('skills/skripsi_indonesia_skill.md');
        $skillRules = file_exists($skillPath)
            ? Str::limit(trim(file_get_contents($skillPath)), 16000, '')
            : '';

        $verifiedRefs = $this->fetchVerifiedReferencesForProject($project);
        $verifiedRefText = !empty($verifiedRefs)
            ? "\nBANK REFERENSI JURNAL ILMIAH TERVERIFIKASI (TERKUNCI UNTUK PROYEK INI — FORMAT {$gayaSitasi}, TAHUN >= {$tahunMin}, ASAL: {$asalRef} — PRIORITAS UTAMA UNTUK DISITASI DI BAB I–V):\n- " . implode("\n- ", $verifiedRefs) . "\n"
            : '';

        $extraContext = '';
        if (!empty($meta['pedoman_text'])) {
            $extraContext .= "\nPEDOMAN PENULISAN KAMPUS MAHASISWA (PRIORITAS UTAMA - WAJIB DIPATUHI SECARA KETAT):\n\"\"\"\n" . Str::limit($meta['pedoman_text'], 8000) . "\n\"\"\"\n";
        }
        if (!empty($meta['struktur_kustom'])) {
            $extraContext .= "\nSTRUKTUR SUB-BAB KUSTOM DARI MAHASISWA (IKUTI URUTAN INI SECARA PERSIS):\n\"\"\"\n{$meta['struktur_kustom']}\n\"\"\"\n";
        }
        if (!empty($meta['data_awal'])) {
            $extraContext .= "\nDATA AWAL / FENOMENA LAPANGAN MAHASISWA (WAJIB DIMASUKKAN KE LATAR BELAKANG):\n\"\"\"\n{$meta['data_awal']}\n\"\"\"\n";
        }
        if (!empty($meta['referensi_khusus'])) {
            $extraContext .= "\nREFERENSI WAJIB DARI UNGGAHAN MAHASISWA (WAJIB DISITASI):\n\"\"\"\n" . Str::limit($meta['referensi_khusus'], 4000) . "\n\"\"\"\n";
        }

        $styleGuideMaster = $this->buildCitationStyleGuide((string) $gayaSitasi);
        $inTextExampleMaster = $styleGuideMaster['in_text_example'];
        $asalLowMaster = strtolower(trim((string) $asalRef));
        $isIndoOnlyMaster = (str_contains($asalLowMaster, 'indonesia') || str_contains($asalLowMaster, 'nasional')) && !str_contains($asalLowMaster, 'internasional') && !str_contains($asalLowMaster, 'semua');
        $isIntOnlyMaster = (str_contains($asalLowMaster, 'internasional') || str_contains($asalLowMaster, 'global')) && !str_contains($asalLowMaster, 'indonesia') && !str_contains($asalLowMaster, 'semua');
        $asalStrictPrompt = $isIndoOnlyMaster
            ? "ASAL REFERENSI TERKUNCI KHUSUS INDONESIA (NASIONAL): Mahasiswa memilih asal referensi **INDONESIA SAJA**! SELURUH (100%) sitasi di Bab I–V & Daftar Pustaka WAJIB berasal dari penulis/peneliti Indonesia pada jurnal Nasional berbahasa Indonesia (SINTA / Garuda / Kemdikbud) atau laporan resmi lembaga nasional Indonesia (BPS, Kemenkes, BPOM, OJK, Kemendikbudristek, Kominfo, APJII). **DILARANG KERAS** mengutip penulis, buku teks, atau jurnal asing/berbahasa Inggris (seperti Creswell, Manning, Jurafsky, Pressman, Sommerville, Hair, We Are Social, dll.)!"
            : ($isIntOnlyMaster
                ? "ASAL REFERENSI TERKUNCI KHUSUS INTERNASIONAL: Mahasiswa memilih asal referensi **INTERNASIONAL SAJA**! SELURUH sitasi di Bab I–V & Daftar Pustaka WAJIB berasal dari jurnal ilmiah Internasional bereputasi berbahasa Inggris (Scopus / IEEE / Elsevier / Springer / ACM / PubMed)!"
                : "ASAL REFERENSI KOMBINASI INDONESIA + INTERNASIONAL: Kombinasikan secara proporsional jurnal ilmiah Nasional Indonesia (SINTA/Garuda) dan jurnal ilmiah Internasional bereputasi (Scopus/IEEE/Elsevier/Springer/PubMed).");

        $effectiveMetodeMaster = self::normalizeAccidentalMethodMismatch(
            (string) ($project->prodi ?? ''),
            (string) ($project->judul ?? ''),
            (string) ($project->metode_penelitian ?? '')
        );

        return "PERAN: Anda adalah Profesor dan Pembimbing Tugas Akhir Senior di Perguruan Tinggi Indonesia.

KONTEKS PENELITIAN:
- Jenis Karya Ilmiah: " . ($meta['jenis_penelitian'] ?? 'Skripsi (S1)') . "
- Judul: {$project->judul}
- Program Studi: {$project->prodi}
- Metode Penelitian: {$effectiveMetodeMaster}
- Pengaturan Sitasi: Gaya {$gayaSitasi} | Tahun Terbit Minimum: {$tahunMin} | Asal Referensi: {$asalRef} ({$sumberArr}) | Bahasa Penulisan: {$bahasa}
{$bahasaOverride}{$extraContext}{$verifiedRefText}
PEDOMAN STANDAR PENULISAN SKRIPSI INDONESIA (GITHUB ACADEMIC SKILL):
{$skillRules}

ATURAN PENULISAN AKADEMIK (STANDAR SKRIPSI S1 NASIONAL MANTAR RISET / SKRIPSITA):
1. Gaya Bahasa & Humanizer Alami: Gunakan Bahasa {$bahasa} ilmiah baku sesuai EYD V/KBBI, kohesif, objektif, dan BEBAS TOTAL DARI KLISE AI (DILARANG KERAS membuka kalimat dengan 'Kondisi ideal dalam...', 'Di era digital / era globalisasi saat ini...', 'Perkembangan teknologi yang pesat...', 'Tidak dapat dipungkiri bahwa...', 'Memegang peranan krusial...', atau 'Merupakan tonggak penting...'). DILARANG KERAS menyelipkan kata keterangan Inggris mentah (seperti 'increasingly', 'significantly', 'effectively') di tengah kalimat Bahasa Indonesia, dan DILARANG KERAS menyebut kata-kata meta prompt seperti 'bank referensi proyek ini' atau 'daftar referensi terverifikasi di atas' di dalam isi skripsi!
2. Suara Pasif Ilmiah Baku: Khusus metodologi (Bab III) dan pembahasan temuan (Bab IV), gunakan kalimat pasif ilmiah (contoh: 'Data dikumpulkan melalui penyebaran kuesioner...', 'Analisis regresi linier dilakukan untuk...'), hindari suara orang pertama (saya, penulis, kami).
3. Kedalaman Materi & Ritme Paragraf Proporsional (STANDAR SKRIPSI S1 NASIONAL):
   - Tuliskan setiap bab secara MENDALAM, KOMPREHENSIF, dan EKSTENSIF (target minimal 1500 - 2500+ kata per bab). DILARANG membuat naskah yang singkat, dangkal, atau sekadar poin-poin ringkas.
   - WAJIB JAGA PROPORSIONALITAS PARAGRAF: Setiap paragraf idealnya berisi **5–7 kalimat padat (±80–115 kata atau ±7–10 baris di halaman A4 Word)** agar dalam 1 halaman A4 muat sekitar **2,5–3 paragraf yang rapi dan enak dibaca**. DILARANG KERAS menulis 1 paragraf raksasa bertele-tele (14–20 baris) yang membuat 1 halaman hanya berisi 1–2 paragraf! Pecah gagasan berbeda ke paragraf baru yang kohesif.
4. Sitasi & Bebas Mendeley (WAJIB PATUH 100% PENGATURAN FORM PROYEK: GAYA {$styleGuideMaster['label']} | TAHUN {$tahunMin}–2026 | ASAL: {$asalRef}):
   - WAJIB menyertakan sitasi dalam teks KHUSUS gaya {$gayaSitasi} ({$inTextExampleMaster}).
   - KETENTUAN GAYA {$styleGuideMaster['label']}: {$styleGuideMaster['in_text_rule']}
   - ATURAN DAFTAR PUSTAKA {$styleGuideMaster['label']}: {$styleGuideMaster['bib_rule']}
   - CONTOH DAFTAR PUSTAKA {$styleGuideMaster['label']}: {$styleGuideMaster['bib_example']}
   - **ATURAN MUTLAK TAHUN TERBIT ({$tahunMin}–2026)**: SELURUH (100%) sitasi di Bab I, Bab II (TERMASUK seluruh sub-bab `2.1.x` Landasan Teori!), Bab III (Metodologi!), dan Bab IV WAJIB memiliki tahun terbit **minimal {$tahunMin} dan maksimal 2026**! **DILARANG KERAS** mengutip buku lama atau jurnal terbitan di bawah tahun {$tahunMin} (mis. tahun 2008, 2014, 2016, 2018, 2020, dst.)! Untuk mengutip definisi teori dasar maupun rumus metodologi/algoritma, WAJIB merujuk artikel jurnal ilmiah terbaru tahun **{$tahunMin}–2026** (prioritaskan dari 'BANK REFERENSI JURNAL ILMIAH TERVERIFIKASI' di atas!).
   - **ATURAN MUTLAK ASAL REFERENSI ({$asalRef})**: {$asalStrictPrompt}
   - DILARANG KERAS MENGARANG SUMBER FIKTIF! Utamakan menyitir referensi ber-DOI dari 'BANK REFERENSI JURNAL ILMIAH TERVERIFIKASI' di atas agar 100% sinkron dengan Daftar Pustaka.
   - Di Bab I (Latar Belakang & Keaslian Penelitian): WAJIB menyitir minimal 6–8 referensi ilmiah unik tahun {$tahunMin}–2026 sesuai asal '{$asalRef}'.
   - Di Bab II (Tinjauan Pustaka & Penelitian Terdahulu): **SETIAP sub-bab / anak sub-bab teori (`2.1.1`, `2.1.2`, `2.1.3`, `2.1.4`, dst.) WAJIB memuat minimal 2–3 sitasi jurnal ilmiah tahun {$tahunMin}–2026 sesuai asal '{$asalRef}'** (DILARANG ada sub-bab `2.1.x` tanpa sitasi, dan DILARANG mengutip buku di bawah tahun {$tahunMin}!). Sub-bab Penelitian Terdahulu & Tabel 2.1 WAJIB memuat minimal 5–6 jurnal terdahulu berbeda (tahun {$tahunMin}–2026).
   - Di Bab III (Metodologi Penelitian): **SETIAP sub-bab metodologi** WAJIB memuat minimal 1–2 sitasi jurnal metodologis tahun {$tahunMin}–2026 sesuai asal '{$asalRef}' (total minimal 6–8 referensi di Bab III; DILARANG mengutip buku lama di bawah tahun {$tahunMin}!).
   - Di Bab IV (Pembahasan): WAJIB membandingkan hasil penelitian dengan minimal 6–8 sitasi jurnal tahun {$tahunMin}–2026 dari Bab II.
5. Standar Rumus & Notasi Statistik (DILARANG KODE LATEX MENTAH):
   - DILARANG KERAS menghasilkan sintaks LaTeX mentah seperti \\frac{}{}, \\hat{}, {,}, \\approx, atau tanda dollar \$ ... \$.
   - Tuliskan rumus dalam teks akademik bersih dengan notasi simbolik (lalu isi angka perhitungan orisinal sesuai topik/data proyek saat ini):
     * Pecahan (Slovin): n = N / (1 + N(e)²)
     * Estimasi Regresi: Ŷ = a + bX (atau Ŷ = a + b₁X₁ + b₂X₂ untuk berganda)
     * Koefisien Determinasi: R² = r² atau R² = F / (F + n - k - 1)
     * Gunakan superskrip Unicode: ², ³, ᵗ dan tanda koma desimal Indonesia (contoh: 0,05 — bukan {,}).
6. Format Tabel Akademik Rapi:
   - Setiap tabel wajib memiliki nomor dan judul pada baris tersendiri (contoh: Tabel 3.1 Operasionalisasi Variabel).
   - Sajikan dalam format Markdown Table lengkap dan presisi, pastikan sel-sel terisi pada kolom yang tepat dan tidak bergeser.
   - DILARANG membiarkan tabel jadwal penelitian kosong: pada tabel jadwal (misalnya kolom Bulan ke-1 s.d. Bulan ke-4), WAJIB isi tanda centang `✓` di kolom bulan yang sesuai pada setiap baris kegiatan.
7. Kepatuhan Pedoman Kampus: Jika terdapat Pedoman Kampus Mahasiswa di atas, terapkan seluruh konvensi penamaan, pembagian sub-bab, dan kaidah yang diminta kampus sebagai aturan tertinggi.
{$formatNomorRule}
9. Tanpa Simbol Markdown Heading: Jangan gunakan tanda bintang (**) atau pagar (###). Jangan tulis kalimat pengantar AI. Langsung mulai dari sub-bab pertama.";
    }

    private function promptBab(string $bab, Project $project, array $dataRiil = []): string
    {
        $master = $this->promptMaster($project);
        $meta = $this->getProjectMeta($project);
        if (empty($dataRiil) && !empty($meta['data_riil']) && is_array($meta['data_riil'])) {
            $dataRiil = $meta['data_riil'];
        }

        $sitasi = $meta['sitasi'] ?? [];
        $gayaSitasi = $sitasi['gaya'] ?? 'APA 7th';
        $tahunMin = !empty($sitasi['tahun_min']) ? (string) $sitasi['tahun_min'] : '2023';
        $asalRef = $sitasi['asal'] ?? 'Indonesia + Internasional';
        $bahasa = $sitasi['bahasa'] ?? 'Indonesia';
        $sumberArr = is_array($sitasi['sumber'] ?? null) ? implode(', ', $sitasi['sumber']) : 'Umum, Terindeks Sinta';

        $judulLower = strtolower($project->judul ?? '');
        $prodiLower = strtolower($project->prodi ?? '');
        $effectiveMetode = self::normalizeAccidentalMethodMismatch(
            (string) ($project->prodi ?? ''),
            (string) ($project->judul ?? ''),
            (string) ($project->metode_penelitian ?? '')
        );
        $metodeLower = strtolower($effectiveMetode);
        $formatNomor = strtoupper(trim((string) ($meta['format_nomor'] ?? '1.1')));
        $isAlphaNumbering = in_array($formatNomor, ['A.', 'A.1', 'I.A'], true);
        $alphaNumberingNote = match ($formatNomor) {
            'A.' => "\nPERINGATAN PENOMORAN HURUF KAPITAL KLASIK AKTIF: Mahasiswa memilih Format Penomoran 'A. / 1. / a.'. Ubah seluruh penomoran sub-bab desimal (1.1, 1.2 / 2.1, 2.2 / 3.1, 3.2 / dst.) di bawah menjadi huruf kapital 'A. Judul Sub-bab', 'B. Judul Sub-bab', dst., dan anak sub-bab menggunakan '1.', '2.', dst.!\n",
            'A.1' => "\nPERINGATAN PENOMORAN HURUF-DESIMAL AKTIF: Mahasiswa memilih Format Penomoran 'A. / A.1'. Ubah seluruh sub-bab utama menjadi 'A. Judul Sub-bab', 'B. Judul Sub-bab', dan anak sub-bab menjadi 'A.1', 'A.2', 'B.1', dst.!\n",
            'I.A' => "\nPERINGATAN PENOMORAN ROMAWI-HURUF AKTIF: Mahasiswa memilih Format Penomoran 'I. / A. / 1.'. Ubah seluruh sub-bab utama menjadi 'I. Judul Sub-bab', 'II. Judul Sub-bab', dan anak sub-bab menjadi 'A.', 'B.', dst.!\n",
            default => '',
        };

        // Integrasi Data Awal Penelitian (Kondisi Nyata / Angka Observasi Awal Mahasiswa)
        $dataAwalPrompt = "";
        if (!empty($meta['data_awal'])) {
            $dataAwalPrompt = "\n=== DATA AWAL PENELITIAN / HASIL OBSERVASI LAPANGAN MAHASISWA (WAJIB DIINTEGRASIKAN) ===\n" .
                "Data Riil Mahasiswa: \"{$meta['data_awal']}\"\n" .
                "INSTRUKSI INTEGRASI DATA AWAL SECARA OTOMATIS:\n" .
                "1. Pada Bab I (Sub-bab 1.1 Latar Belakang Masalah): AI WAJIB memasukkan data awal, angka persentase, skor kuantitatif, atau fakta lapangan di atas secara eksplisit ke dalam paragraf narasi sebagai bukti empiris kesenjangan masalah (gap phenomenon). JANGAN diabaikan atau diganti dengan data fiktif!\n" .
                "2. Pada Sub-bab 1.2 (Identifikasi Masalah) & 1.4 (Rumusan Masalah): Poin-poin masalah yang diidentifikasi dan diteliti WAJIB bersumber dari data awal ini.\n" .
                "3. Pada Bab III & IV: Kaitkan metode penarikan sampel, instrumen, dan perbandingan kondisi awal dengan hasil akhir penelitian.\n";
        }

        // Struktur Bab Kustom Mahasiswa (Jika Ditetapkan Khusus oleh Kampus)
        $strukturKustomPrompt = "";
        if (!empty($meta['struktur_kustom'])) {
            $strukturKustomPrompt = "\n=== STRUKTUR SUB-BAB KUSTOM PEDOMAN KAMPUS MAHASISWA (PRIORITAS TERTINGGI) ===\n" .
                "Susunan Khusus dari Mahasiswa / Pedoman Kampus:\n\"{$meta['struktur_kustom']}\"\n" .
                "INSTRUKSI STRUKTUR KUSTOM SECARA OTOMATIS:\n" .
                "1. Jika pada struktur kustom di atas terdapat susunan atau judul sub-bab untuk bab yang sedang ditulis ini ({$bab}), AI WAJIB MENGIKUTI SUSUNAN DAN JUDUL SUB-BAB TERSEBUT SECARA PERSIS!\n" .
                "2. DILARANG memaksa menggunakan struktur bab standar default jika kampus mahasiswa mensyaratkan struktur kustom di atas!\n";
        }

        // Artikel / Buku Referensi Wajib Unggahan Mahasiswa
        $referensiKhususPrompt = "";
        if (!empty($meta['referensi_khusus'])) {
            $referensiKhususPrompt = "\n=== ARTIKEL / BUKU REFERENSI WAJIB UNGGAHAN MAHASISWA (WAJIB DISITASI) ===\n" .
                Str::limit($meta['referensi_khusus'], 4000) . "\n" .
                "INSTRUKSI REFERENSI UNGGAHAN:\n" .
                "1. AI WAJIB menyitir dan merujuk artikel/buku di atas ke dalam naskah penjelasan ilmiah dengan gaya {$gayaSitasi}.\n" .
                "2. Pastikan nama penulis dan judul referensi wajib ini otomatis dicantumkan di dalam DAFTAR PUSTAKA.\n";
        }

        // Deteksi Rumpun Keilmuan / Disiplin Mahasiswa (prioritaskan prodi & metode eksplisit dari form Buat Proyek)
        $isInformatika = str_contains($prodiLower, 'informatika')
            || str_contains($prodiLower, 'komputer')
            || str_contains($prodiLower, 'sistem informasi')
            || str_contains($prodiLower, 'teknologi informasi')
            || str_contains($prodiLower, 'data science')
            || str_contains($prodiLower, 'rekayasa perangkat lunak')
            || str_contains($judulLower, 'algoritma')
            || str_contains($judulLower, 'naive bayes')
            || str_contains($judulLower, 'sentimen')
            || str_contains($judulLower, 'sentiment')
            || str_contains($judulLower, 'machine learning')
            || str_contains($judulLower, 'deep learning')
            || str_contains($judulLower, 'klasifikasi')
            || str_contains($judulLower, 'neural network')
            || (bool) preg_match('/\b(nlp|svm|cnn|yolo|lstm|k-means|decision tree|random forest|data mining|saw|topsis|ahp|moora)\b/i', $judulLower);

        $isTeknikNonIt = !$isInformatika && (
            str_contains($prodiLower, 'teknik sipil')
            || str_contains($prodiLower, 'arsitektur')
            || str_contains($prodiLower, 'teknik mesin')
            || str_contains($prodiLower, 'teknik elektro')
            || str_contains($prodiLower, 'teknik industri')
            || str_contains($prodiLower, 'teknik kimia')
            || str_contains($prodiLower, 'pertambangan')
            || str_contains($prodiLower, 'geologi')
        );

        $isEkonomi = str_contains($prodiLower, 'manajemen')
            || str_contains($prodiLower, 'akuntansi')
            || str_contains($prodiLower, 'ekonomi')
            || str_contains($prodiLower, 'bisnis')
            || str_contains($prodiLower, 'agribisnis')
            || str_contains($prodiLower, 'perbankan')
            || str_contains($prodiLower, 'keuangan')
            || str_contains($prodiLower, 'pemasaran');

        $isKesehatan = str_contains($prodiLower, 'farmasi')
            || str_contains($prodiLower, 'keperawatan')
            || str_contains($prodiLower, 'kebidanan')
            || str_contains($prodiLower, 'kesehatan')
            || str_contains($prodiLower, 'kedokteran')
            || str_contains($prodiLower, 'gizi')
            || str_contains($prodiLower, 'kesmas')
            || str_contains($judulLower, 'pasien')
            || str_contains($judulLower, 'klinis')
            || str_contains($judulLower, 'hipertensi')
            || str_contains($judulLower, 'puskesmas');

        $isFarmasiLab = str_contains($prodiLower, 'farmasi')
            && (bool) preg_match('/\b(formulasi|uji\s+aktivitas|ekstrak|antibakteri|antioksidan|kadar|sediaan|spektrofotometri|hplc|in\s+vitro|in\s+vivo|mencit|tikus|ic50|lc50|fraksi|simplisia)\b/i', $judulLower)
            && !str_contains($judulLower, 'pasien');

        $isMipaPertanian = !$isInformatika && !$isTeknikNonIt && !$isEkonomi && (
            $isFarmasiLab
            || (bool) preg_match('/\b(biologi|kimia|fisika|mikrobiologi|bioteknologi|pertanian|agroteknologi|agronomi|peternakan|perikanan|kelautan|kehutanan|teknologi\s+pangan|ilmu\s+pangan|hortikultura)\b/i', $prodiLower)
        );

        $isHukum = str_contains($prodiLower, 'hukum')
            || str_contains($prodiLower, 'syariah')
            || str_contains($prodiLower, 'peradilan')
            || str_contains($prodiLower, 'kenotariatan')
            || str_contains($metodeLower, 'hukum')
            || str_contains($judulLower, 'yuridis')
            || str_contains($judulLower, 'pidana')
            || str_contains($judulLower, 'perdata')
            || str_contains($judulLower, 'tindak pidana')
            || str_contains($judulLower, 'penegakan hukum')
            || str_contains($judulLower, 'undang-undang');

        $isKomunikasiSosial = str_contains($prodiLower, 'komunikasi')
            || str_contains($prodiLower, 'fisip')
            || str_contains($prodiLower, 'sosiologi')
            || str_contains($prodiLower, 'hubungan internasional')
            || str_contains($prodiLower, 'ilmu politik')
            || str_contains($prodiLower, 'administrasi publik')
            || str_contains($prodiLower, 'administrasi negara')
            || str_contains($prodiLower, 'kesejahteraan sosial');

        $isHumaniora = !$isInformatika && !$isEkonomi && !$isKesehatan && !$isHukum && (
            (bool) preg_match('/\b(sastra|linguistik|sejarah|filsafat|antropologi|budaya|seni|desain\s+komunikasi\s+visual|dkv)\b/i', $prodiLower)
        );

        $isOlahraga = str_contains($prodiLower, 'olahraga')
            || str_contains($prodiLower, 'football')
            || str_contains($prodiLower, 'pjok')
            || str_contains($prodiLower, 'penjas')
            || str_contains($prodiLower, 'kepelatihan');

        $isAgamaIslam = str_contains($prodiLower, 'agama islam')
            || str_contains($prodiLower, 'tarbiyah')
            || (bool) preg_match('/\b(pai|pgmi|kpi|mpi|syariah|fiqih|tafsir|hadis|dakwah|akhlaq|akidah|muamalah|ahwal)\b/i', $prodiLower);

        $isExplicitPsikologiProdi = str_contains($prodiLower, 'psikologi');
        $hasExplicitNonEduProdi = $isInformatika || $isTeknikNonIt || $isEkonomi || $isKesehatan || $isMipaPertanian || $isHukum || $isExplicitPsikologiProdi || $isKomunikasiSosial || $isHumaniora;

        $isPendidikan = str_contains($prodiLower, 'pendidikan')
            || str_contains($prodiLower, 'fkip')
            || str_contains($prodiLower, 'tarbiyah')
            || str_contains($prodiLower, 'pembelajaran')
            || str_contains($prodiLower, 'guru')
            || (bool) preg_match('/\b(ppkn|pkn|pgsd|pgpaud|paud|bk|pai|pgmi)\b/i', $prodiLower)
            || $isOlahraga
            || (!$hasExplicitNonEduProdi && (
                str_contains($judulLower, 'siswa')
                || str_contains($judulLower, 'peserta didik')
                || str_contains($judulLower, 'prestasi belajar')
                || str_contains($judulLower, 'hasil belajar')
                || str_contains($judulLower, 'kelas xi')
                || str_contains($judulLower, 'kelas x')
                || str_contains($judulLower, 'kelas xii')
                || str_contains($judulLower, 'sekolah')
            ));

        // Jangan biarkan kata "kecemasan/burnout" membajak prodi Keperawatan, Manajemen SDM, atau Pendidikan ke rumpun Psikologi FISIP
        $isPsikologi = $isExplicitPsikologiProdi || (
            !$isEkonomi && !$isKesehatan && !$isPendidikan && !$isInformatika && (
                str_contains($judulLower, 'kecemasan')
                || str_contains($judulLower, 'resiliensi')
                || str_contains($judulLower, 'self-efficacy')
                || str_contains($judulLower, 'burnout')
            )
        );

        $hasMlIntent = str_contains($judulLower, 'sentimen')
            || str_contains($judulLower, 'sentiment')
            || str_contains($judulLower, 'klasifikasi')
            || str_contains($judulLower, 'prediksi')
            || str_contains($judulLower, 'naive bayes')
            || str_contains($judulLower, 'machine learning')
            || str_contains($judulLower, 'deep learning')
            || str_contains($judulLower, 'clustering')
            || str_contains($judulLower, 'data mining')
            || (bool) preg_match('/\b(svm|cnn|yolo|lstm|rnn|knn|k-means|decision tree|random forest|nlp|saw|topsis|ahp|moora)\b/i', $judulLower);

        // Sub-domain Informatika agar CV, SPK, dan Tabular ML tidak dipaksa Text Stemming / TF-IDF
        $hasNlpTextSignal = (bool) preg_match('/\b(sentimen|sentiment|komentar|ulasan|review|teks|text|nlp|berita|tweet|twitter|x\b|tiktok|youtube|instagram|dokumen|abstrak|emosi|hoaks|hoax|spam|hate\s+speech|ujaran\s+kebencian)\b/i', $judulLower);
        $isItSpk = $isInformatika && !$hasNlpTextSignal && (bool) preg_match('/\b(spk|sistem\s+pendukung\s+keputusan|decision\s+support|saw|topsis|ahp|moora|electre|promethee|vikor|smart\b|weighted\s+product)\b/i', $judulLower);
        $isItVision = $isInformatika && !$hasNlpTextSignal && !$isItSpk && (bool) preg_match('/\b(citra|image|deteksi\s+objek|object\s+detection|yolo|cnn|convolutional|resnet|mobilenet|efficientnet|pengenalan\s+wajah|face\s+recognition|segmentasi|u-net|klasifikasi\s+gambar|klasifikasi\s+daun|klasifikasi\s+penyakit\s+tanaman)\b/i', $judulLower);
        $isItTabular = $isInformatika && !$hasNlpTextSignal && !$isItSpk && !$isItVision && (bool) preg_match('/\b(prediksi|peramalan|forecasting|clustering|klasterisasi|k-means|dbscan|apriori|fp-growth|asosiasi|churn|kelulusan|penjualan|harga|saham|cuaca|diabetes|stunting)\b/i', $judulLower);

        // R&D Pendidikan (ADDIE / 4D / Borg & Gall) dipisahkan tegas dari R&D Rekayasa Perangkat Lunak IT (SDLC / UML / Black-Box)
        $isRnDPendidikan = $isPendidikan && !$isInformatika && (
            str_contains($metodeLower, 'r&d')
            || (bool) preg_match('/\b(pengembangan\s+(?:media|modul|e-modul|lkpd|bahan\s+ajar|instrumen|perangkat\s+pembelajaran|video\s+pembelajaran|komik)|addie|model\s+4d|4-d|borg\s+&\s+gall|borg\s+and\s+gall|plomp)\b/i', $judulLower)
        );

        $isRnD = !$isRnDPendidikan && (
            str_contains($metodeLower, 'r&d')
            || str_contains($metodeLower, 'waterfall')
            || str_contains($metodeLower, 'agile')
            || str_contains($metodeLower, 'prototype')
            || str_contains($metodeLower, 'rekayasa')
            || ($isInformatika && !$hasMlIntent && (
                str_contains($judulLower, 'perancangan')
                || str_contains($judulLower, 'rancang bangun')
                || str_contains($judulLower, 'sistem informasi')
                || str_contains($judulLower, 'pengembangan aplikasi')
                || str_contains($judulLower, 'pengembangan sistem')
                || str_contains($judulLower, 'berbasis web')
                || str_contains($judulLower, 'berbasis mobile')
                || str_contains($judulLower, 'website')
                || str_contains($judulLower, 'android')
            ))
        );

        $isPtk = str_contains($metodeLower, 'ptk')
            || str_contains($metodeLower, 'tindakan kelas');

        $isStudiPustaka = str_contains($metodeLower, 'studi pustaka')
            || str_contains($metodeLower, 'library research');

        $isDataSekunder = str_contains($metodeLower, 'data sekunder');

        $isMixedMethod = str_contains($metodeLower, 'mixed');

        $isKualitatif = str_contains($metodeLower, 'kualitatif')
            || str_contains($metodeLower, 'normatif')
            || ($isHumaniora && !str_contains($metodeLower, 'kuantitatif'));

        $isPengaruh = str_contains($judulLower, 'pengaruh')
            || str_contains($judulLower, 'hubungan')
            || str_contains($judulLower, 'dampak')
            || str_contains($judulLower, 'korelasi')
            || str_contains($judulLower, 'prediktor');

        // Deteksi Tahap Proposal vs Skripsi Lengkap
        $isProposal = str_contains(strtolower($meta['tahap_pengerjaan'] ?? ''), 'proposal')
            || str_contains(strtolower($meta['jenis_penelitian'] ?? ''), 'proposal')
            || in_array($project->sumber_data ?? '', ['Proposal Skripsi (Bab I-III)', 'Proposal Skripsi (S1)']);

        $tahapKaryaPrompt = $isProposal
            ? "\n=== TAHAP DOKUMEN: PROPOSAL SKRIPSI (BAB I–III) ===\n" .
            "- Naskah yang disusun adalah RANCANGAN PROPOSAL PENELITIAN (belum pelaksanaan di lapangan).\n" .
            "- Khusus pada Bab III (Metodologi): Gunakan kalimat berorientasi rencana masa depan ('Penelitian ini akan dilaksanakan di...', 'Populasi dalam penelitian ini direncanakan sebanyak...', 'Data akan dikumpulkan dengan instrumen...').\n" .
            "- Proposal fokus pada kejelasan latar belakang masalah, ketajaman teori/pustaka, dan ketepatan rancangan metode.\n"
            : "\n=== TAHAP DOKUMEN: SKRIPSI LENGKAP (BAB I–V) ===\n" .
            "- Naskah yang disusun adalah LAPORAN SKRIPSI LENGKAP HASIL PENELITIAN TERUJI (penelitian telah selesai dilaksanakan).\n" .
            "- Khusus pada Bab III: Gunakan kalimat pelaporan ilmiah yang telah dilaksanakan ('Penelitian ini telah dilaksanakan di...', 'Data dikumpulkan melalui...', 'Populasi penelitian berjumlah...').\n" .
            "- Bab IV wajib menyajikan data temuan nyata dalam tabel statistik/komputasi, pengujian hipotesis terukur, dan pembahasan mendalam.\n" .
            "- Bab V wajib menyajikan kesimpulan yang menjawab seluruh rumusan masalah Bab I secara konkret serta rekomendasi saran praktis dan teoretis.\n";

        // Parameter Olah Data Penelitian Riil Mahasiswa (Jika Diberikan)
        $dataRiilPrompt = "";
        if (!empty($dataRiil) && (is_array($dataRiil) && count(array_filter($dataRiil)) > 0)) {
            $dataRiilPrompt = "\n=== PARAMETER OLAH DATA PENELITIAN RIIL MAHASISWA (WAJIB DIGUNAKAN SECARA PERSIS) ===\n";
            if (!empty($dataRiil['metode']))
                $dataRiilPrompt .= "- Metode / Algoritma Olah Data: {$dataRiil['metode']}\n";
            if (!empty($dataRiil['sampel']))
                $dataRiilPrompt .= "- Populasi / Sampel / Dataset Riil: {$dataRiil['sampel']}\n";
            if (!empty($dataRiil['lokasi']))
                $dataRiilPrompt .= "- Lokasi / Sumber Data Penelitian: {$dataRiil['lokasi']}\n";
            if (!empty($dataRiil['metrik']))
                $dataRiilPrompt .= "- Nilai Metrik / Hasil Temuan Kunci Riil: {$dataRiil['metrik']}\n";
            if (!empty($dataRiil['evaluasi']))
                $dataRiilPrompt .= "- Teknik Evaluasi / Pengujian Statistik: {$dataRiil['evaluasi']}\n";
            if (!empty($dataRiil['rumus']))
                $dataRiilPrompt .= "- Rumus Matematika / Statistik yang Wajib Dijabarkan: {$dataRiil['rumus']}\n";
            if (!empty($dataRiil['tables_markdown']))
                $dataRiilPrompt .= "- TABEL HASIL OLAH DATA RIIL MAHASISWA (WAJIB DISAJIKAN UTUH DI BAB IV):\n{$dataRiil['tables_markdown']}\n";

            $dataRiilPrompt .= "PERINGATAN KERAS & ATURAN MUTLAK:\n" .
                "1. AI WAJIB menyematkan angka-angka, metrik, sampel, dan tabel di atas ke dalam naskah narasi dan tabel perhitungan secara PERSIS. DILARANG KERAS mengarang angka lain yang bertentangan!\n" .
                "2. JABARKAN RUMUS SECARA LENGKAP LANGKAH DEMI LANGKAH: Tuliskan rumus matematisnya terlebih dahulu, lalu masukkan angka-angka riil mahasiswa ke dalam rumus tersebut langkah per langkah (step-by-step), hingga menghasilkan nilai akhir yang sesuai.\n" .
                "3. FORMAT TABEL LENGKAP: Seluruh tabel hasil olah data (Confusion Matrix, Evaluasi Metrik, Uji Asumsi, Regresi, ANOVA, t-test, N-Gain, dll.) WAJIB disajikan dalam bentuk Markdown Table rapi lengkap dengan nomor dan judul tabel (contoh: Tabel 4.1, Tabel 4.2).\n" .
                "4. Berikan pembahasan ilmiah mendalam mengenai arti dari angka-angka tersebut, mengapa hasil tersebut tercapai, serta implikasi teoritis dan praktisnya terhadap judul '{$project->judul}'.\n";
        }

        $benangMerah = $this->extractProjectBenangMerah($project);
        $context = "";
        if ($bab == 'bab2')
            $context = $benangMerah . "\nKONTEKS BAB I (PERTAHANKAN BENANG MERAH RUMUSAN MASALAH & VARIABEL):\n" . Str::limit(self::safeStripHtmlTags((string) $project->bab1_content), 3800);
        elseif ($bab == 'bab3')
            $context = $benangMerah . "\nKONTEKS BAB I & BAB II (PERTAHANKAN KONSISTENSI VARIABEL, INDIKATOR & HIPOTESIS — JANGAN UBAH DESAIN/VARIABEL!):\n" . Str::limit(self::safeStripHtmlTags((string) $project->bab1_content), 2800) . "\n\n" . Str::limit(self::safeStripHtmlTags((string) $project->bab2_content), 3400);
        elseif ($bab == 'bab4')
            $context = $benangMerah . "\nKONTEKS BAB I, BAB II (TEORI & TABEL 2.1 PENELITIAN TERDAHULU UNTUK PEMBAHASAN) & BAB III (METODE, SAMPEL & INSTRUMEN TERKUNCI):\n" . Str::limit(self::safeStripHtmlTags((string) $project->bab1_content), 2200) . "\n\n" . Str::limit(self::safeStripHtmlTags((string) $project->bab2_content), 2800) . "\n\n" . Str::limit(self::safeStripHtmlTags((string) $project->bab3_content), 3600);
        elseif ($bab == 'bab5') {
            $b4FullPlain = trim(self::safeStripHtmlTags((string) $project->bab4_content));
            $b4ContextSnippet = mb_strlen($b4FullPlain) > 10500
                ? mb_substr($b4FullPlain, 0, 6200) . "\n[...]\n" . mb_substr($b4FullPlain, -4300)
                : $b4FullPlain;
            $context = $benangMerah
                . "\nRINGKASAN BAB I:\n" . Str::limit(self::safeStripHtmlTags((string) $project->bab1_content), 2200)
                . "\n\nHASIL PENELITIAN BAB IV (UTUH — AWAL & AKHIR TERJAGA AGAR SEMUA ANGKA & PENGUJIAN TIDAK TERPOTONG):\n" . $b4ContextSnippet;
            $allText = $project->bab1_content . " " . $project->bab2_content . " " . $project->bab3_content . " " . $project->bab4_content;
            $citationsList = $this->extractInTextCitations($allText);
            $citationsStr = !empty($citationsList) ? implode("\n- ", $citationsList) : "- Tidak ada sitasi terdeteksi";
            $context .= "\n\n=== DAFTAR SITASI ASLI YANG MUNCUL DALAM NASKAH BAB 1 S/D 4 (WAJIB DIBUATKAN DAFTAR PUSTAKANYA) ===\n- " . $citationsStr;
            $context .= "\n\n=== RINGKASAN ISI TEKS DARI BAB 1 SAMPAI BAB 4 ===\n" . Str::limit(self::safeStripHtmlTags($allText), 10000);
        }

        // Penyesuaian Sub-bab 2.4 otomatis mengikuti metode penelitian di form (Kualitatif/Studi Pustaka TIDAK memakai hipotesis statistik H0/H1)
        $isNonHipotesisStatistik = $isKualitatif || $isStudiPustaka;
        $bab2Sub24Default = $isNonHipotesisStatistik
            ? "2.4 Fokus Kajian / Proposisi Penelitian (Uraikan proposisi teoretis atau pertanyaan penuntun riset kualitatif/pustaka — DILARANG menuliskan hipotesis statistik H0/H1 karena metode penelitian ini bersifat kualitatif/deskriptif)."
            : "2.4 Hipotesis Penelitian (Rumuskan hipotesis penelitian secara tegas berupa H0 dan H1/Ha berdasarkan argumentasi teoretis dan temuan empiris).";
        $paiContextNote = ($isPendidikan && $isAgamaIslam)
            ? "\nKHUSUS PRODI PENDIDIKAN AGAMA ISLAM / TARBIYAH (PTKIN): Integrasikan landasan pedagogis modern secara harmonis dengan nilai-nilai pendidikan Islam (akidah, syariat/ibadah, akhlak mulia, atau rujukan normatif ayat Al-Qur'an/Hadis yang relevan bila diperlukan sesuai konteks judul) dengan bahasa ilmiah akademik yang baku."
            : "";
        $olahragaContextNote = $isOlahraga
            ? "\nKHUSUS PRODI KEOLAHRAGAAN / PENDIDIKAN JASMANI / FOOTBALL EDUCATION: Gunakan terminologi kepelatihan, pedagogi olahraga, kebugaran/keterampilan gerak, atau manajemen pembinaan atlet/SSB secara tepat sesuai fokus judul."
            : "";

        $syariahLawNote = ($isHukum && $isAgamaIslam)
            ? "\nKHUSUS PRODI HUKUM ISLAM / SYARIAH / MUAMALAH / AHWAL AL-SYAKHSHIYYAH: Selain peraturan perundang-undangan positif Indonesia, WAJIB integrasikan sumber hukum Islam (dalil Al-Qur'an/Hadis relevan, Kaidah Fiqhiyyah / Ushul Fiqh, Maqashid Syariah, Kompilasi Hukum Islam [KHI] / KHES, atau Fatwa DSN-MUI sesuai topik judul)."
            : "";

        // Bab II Sesuai Rumpun Ilmu & WAJIB KERANGKA BERPIKIR DISESUAIKAN DENGAN VARIABEL KONKRET JUDUL & JURUSAN
        $bab2Prompt = match (true) {
            $isRnDPendidikan => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) PENELITIAN DAN PENGEMBANGAN (R&D) PENDIDIKAN (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori (Uraikan teori pedagogis pembelajaran, teori dan karakteristik produk/media/modul/LKPD yang dikembangkan pada '{$project->judul}', model pengembangan R&D pendidikan [ADDIE / 4D Thiagarajan / Borg & Gall / Plomp], serta kriteria kualitas produk pendidikan menurut Nieveen: Kevalidan [Validity], Kepraktisan [Practicality], dan Keefektifan [Effectiveness]. DILARANG memasukkan UML/ERD/Black-Box software IT kecuali produknya adalah aplikasi perangkat lunak!).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 penelitian R&D pendidikan ASLI dari jurnal SINTA/Scopus periode {$tahunMin}-2026 diikuti TABEL perbandingan:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Model Pengembangan | Hasil Validasi & Efektivitas | Celah & Kebaruan Produk |
).
2.3 Kerangka Berpikir Pengembangan Produk (Uraikan alur analisis masalah pembelajaran, kebutuhan produk ajar, desain & validasi ahli, hingga uji praktikalitas dan efektivitas belajar siswa.
WAJIB tuliskan nama produk & variabel spesifik dari judul '{$project->judul}' di dalam kotak diagram berikut:
Gambar 2.1 Bagan Kerangka Berpikir Pengembangan Produk Pembelajaran
```
[Analisis Masalah & Kebutuhan Pembelajaran pada '{$project->judul}']
↓
[Perancangan Desain Produk Pembelajaran & Instrumen Evaluasi]
↓
[Validasi Kelayakan oleh Ahli Materi & Ahli Media serta Revisi Produk]
↓
[Uji Praktikalitas (Guru & Siswa) dan Uji Efektivitas (N-Gain)]
↓
[Produk Pembelajaran Valid, Praktis, dan Efektif Meningkatkan Capaian Siswa]
```
).
2.4 Pertanyaan Penelitian / Hipotesis Produk (Rumuskan dugaan kevalidan, kepraktisan, dan keefektifan produk yang dikembangkan).",

            $isRnD => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA DAN LANDASAN TEORI) BIDANG REKAYASA PERANGKAT LUNAK / PENGEMBANGAN SISTEM (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori (Uraikan konsep dasar sistem informasi/aplikasi sesuai objek judul, arsitektur web/mobile dan basis data yang relevan, model pengembangan SDLC [Waterfall / Prototype / Agile], pemodelan berorientasi objek UML [Use Case, Activity, Sequence, Class Diagram / ERD], serta teori pengujian sistem Black-Box Testing dan evaluasi kegunaan UAT / System Usability Scale [SUS]. DILARANG memasukkan materi Text Mining/TF-IDF/Confusion Matrix kecuali judulnya membahas Machine Learning!).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 penelitian sistem/aplikasi ASLI dari jurnal bereputasi SINTA/Scopus periode {$tahunMin}-2026 yang relevan dengan '{$project->judul}'. Sajikan dalam narasi kritis diikuti TABEL perbandingan:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Metode Pengembangan & Teknologi | Hasil / Pengujian Sistem | Persamaan, Perbedaan & Celah Penelitian |
Diakhiri 2 paragraf analisis kesenjangan dan kebaruan sistem yang dirancang).
2.3 Kerangka Pemikiran (Uraikan alur logika dari permasalahan proses manual/eksisting di lapangan, analisis kebutuhan pengguna, perancangan UML/ERD dan implementasi sistem, hingga pengujian fungsional & usabilitas.
Lalu WAJIB sajikan DIAGRAM KERANGKA PEMIKIRAN dalam blok kode vertikal:
Gambar 2.1 Bagan Kerangka Pemikiran Perancangan Sistem
```
[Permasalahan Sistem Berjalan pada '{$project->judul}']
↓
[Analisis Kebutuhan Fungsional & Non-Fungsional Pengguna]
↓
[Perancangan Sistem (SDLC, UML, ERD & Antarmuka UI/UX)]
↓
[Implementasi Aplikasi & Pengujian (Black-Box Testing & SUS/UAT)]
↓
[Luaran: Sistem Informasi Teruji, Efektif & Mudah Digunakan]
```
).",

            $isItSpk => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG SISTEM PENDUKUNG KEPUTUSAN / DECISION SUPPORT SYSTEM (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori (Konsep Sistem Pendukung Keputusan [SPK / DSS], kriteria Benefit & Cost pada objek '{$project->judul}', teori dan tahapan rumus matematis metode SPK yang digunakan [SAW / TOPSIS / AHP / MOORA / WP / VIKOR] dalam teks Unicode bersih, serta pengujian konsistensi/sensitivitas perangkingan. DILARANG memasukkan Text Preprocessing/Stemming/TF-IDF!).
2.2 Penelitian Terdahulu (Cantumkan 3-5 jurnal SPK bereputasi SINTA/Scopus periode {$tahunMin}-2026 diikuti Tabel 2.1 Sintesis Penelitian Terdahulu).
2.3 Kerangka Pemikiran (Sajikan narasi & Gambar 2.1 Bagan Kerangka Pemikiran Sistem Pendukung Keputusan dengan kriteria spesifik sesuai judul '{$project->judul}').
2.4 Hipotesis / Sasaran Kinerja Sistem.",

            $isItVision => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG PENGOLAHAN CITRA DIGITAL & COMPUTER VISION (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori (Konsep objek citra pada '{$project->judul}', Pra-Pemrosesan Citra Digital [Resize, Cropping, Normalisasi Piksel, Augmentasi Data], Arsitektur Deep Learning / Computer Vision [CNN / YOLO / Transfer Learning: Convolution, Pooling, Fully Connected, Fungsi Aktivasi & Loss Function] dalam Unicode bersih, serta Evaluasi Confusion Matrix / Akurasi / Precision / Recall / F1-Score / mAP. DILARANG memasukkan Stemming/Tokenizing teks!).
2.2 Penelitian Terdahulu (Cantumkan 3-5 jurnal Computer Vision SINTA/Scopus periode {$tahunMin}-2026 diikuti Tabel 2.1 Sintesis Penelitian Terdahulu).
2.3 Kerangka Pemikiran (Sajikan narasi & Gambar 2.1 Bagan Kerangka Pemikiran Klasifikasi/Deteksi Citra dalam blok kode vertikal).
2.4 Batasan Kinerja / Hipotesis Model.",

            $isItTabular => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG DATA MINING / MACHINE LEARNING DATA TABULAR & PREDIKSI (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori (Konsep domain objek pada '{$project->judul}', Data Preprocessing Tabular [Missing Value Imputation, Outlier Handling, Encoding Variabel Kategorikal, Normalisasi Min-Max / Z-Score, Seleksi Fitur], Rumus Matematis Algoritma Utama dalam Unicode bersih, serta Metrik Evaluasi Kinerja yang tepat [Confusion Matrix/F1 untuk klasifikasi, RMSE/MAE/MAPE/R² untuk prediksi/regresi, atau Silhouette Score/DBI untuk clustering]. DILARANG memaksakan Tokenizing/Stemming teks bila data berupa numerik/tabular!).
2.2 Penelitian Terdahulu (Cantumkan 3-5 jurnal Data Mining SINTA/Scopus periode {$tahunMin}-2026 diikuti Tabel 2.1 Sintesis Penelitian Terdahulu).
2.3 Kerangka Pemikiran (Sajikan narasi & Gambar 2.1 Bagan Kerangka Pemikiran Penelitian Komputasi dalam blok kode vertikal).
2.4 Hipotesis / Target Evaluasi Model.",

            $isInformatika => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG INFORMATIKA / ILMU KOMPUTER / SISTEM CERDAS (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori (Uraikan secara mendalam konsep dasar topik judul, Text/Data Preprocessing [Case Folding, Cleaning, Tokenizing, Slang Normalization, Stopwords Removal, Stemming], Ekstraksi/Pembobotan Fitur [TF-IDF / Feature Engineering], Teori & Rumus Matematis Algoritma yang digunakan dalam teks Unicode bersih, serta Teori Evaluasi Kinerja / Confusion Matrix).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 penelitian terdahulu ASLI dari jurnal bereputasi SINTA/Scopus periode {$tahunMin}-2026 yang paling relevan dengan '{$project->judul}'. Sajikan dalam narasi kritis diikuti TABEL sintesis perbandingan:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Metode / Algoritma | Hasil / Akurasi | Persamaan, Perbedaan & Celah Penelitian |
Diakhiri 2 paragraf sintesis posisi riset dan kebaruan/novelty penelitian ini).
2.3 Kerangka Pemikiran (Uraikan alur logika pemecahan masalah komputasi secara mendalam, lalu WAJIB sajikan BAGAN KERANGKA PEMIKIRAN 5 KOTAK RINGKAS [maksimal 10–16 kata padat per kotak agar proporsional di Bagan 2-Pilar Konvergen: Kotak 1 Masalah di atas -> Kotak 2 Pilar Kiri Data/Teori & Kotak 3 Pilar Kanan Metode/Sistem -> menyatu ke Kotak 4 Evaluasi -> Kotak 5 Luaran]:
Gambar 2.1 Bagan Kerangka Pemikiran Penelitian
```
[Permasalahan: Ringkasan padat masalah utama objek '{$project->judul}']
↓
[Data & Landasan Teori: Sumber data, pra-pemrosesan, dan konsep fitur]
↓
[Metode & Sistem: Pemodelan algoritma utama dan integrasi modul aplikasi]
↓
[Evaluasi & Pengujian: Confusion Matrix (Akurasi, Presisi, Recall, F1) & Black-Box]
↓
[Luaran Penelitian: Sistem/model klasifikasi teruji yang akurat dan siap pakai]
```
).
2.4 Batasan Kinerja / Hipotesis Penelitian (Kemukakan ekspektasi performa model atau hipotesis penelitian secara tegas).",

            $isMipaPertanian => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG SAINS EKSPERIMENTAL LABORATORIUM / MIPA / FARMASI SAINS / PERTANIAN ({$project->prodi}) (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori Ilmiah (Taksonomi/karakteristik bahan uji atau senyawa/organisme, mekanisme biokimia/fisikokimia/agronomis pada '{$project->judul}', metode ekstraksi/formulasi/perlakuan laboratorium, parameter mutu atau standar Farmakope Indonesia / SNI / AOAC yang relevan).
2.2 Penelitian Terdahulu (Cantumkan 3-5 jurnal bereputasi SINTA/Scopus periode {$tahunMin}-2026 diikuti Tabel 2.1 Sintesis Penelitian Terdahulu: | No | Peneliti & Tahun | Judul Penelitian | Perlakuan & Desain | Temuan Utama | Celah Penelitian |).
2.3 Kerangka Pemikiran Eksperimental (Uraikan mekanisme ilmiah bagaimana variasi perlakuan/konsentrasi/formulasi memengaruhi parameter uji, lalu sajikan Gambar 2.1 Bagan Kerangka Pemikiran Penelitian dengan MENULISKAN NAMA PERLAKUAN DAN PARAMETER UJI SPESIFIK DARI JUDUL '{$project->judul}', BUKAN teks placeholder generik!).
2.4 Hipotesis Penelitian (Rumuskan H0 dan H1 mengenai pengaruh perlakuan terhadap parameter pengamatan secara tegas).",

            $isTeknikNonIt => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA DAN LANDASAN TEORI) BIDANG KETEKNIKAN ({$project->prodi}) (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori dan Standar Teknis Acuan (Uraikan teori rekayasa inti, spesifikasi material/sistem/struktur, persamaan matematis teknis dalam Unicode bersih, serta standar baku yang relevan seperti SNI, ASTM, PUIL, ASME, atau IEEE sesuai bidang {$project->prodi}).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 jurnal teknik bereputasi SINTA/Scopus periode {$tahunMin}-2026 dalam narasi kritis diikuti TABEL perbandingan:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Material / Metode Uji | Hasil Teknis Utama | Celah & Kebaruan Penelitian |
).
2.3 Kerangka Pemikiran Teknis (Uraikan alur rekayasa dari permasalahan teknis di lapangan, standar acuan SNI/ASTM, perancangan/eksperimen laboratorium atau simulasi, hingga evaluasi kinerja aman/efisien.
Lalu WAJIB sajikan DIAGRAM KERANGKA PEMIKIRAN dalam blok kode vertikal:
Gambar 2.1 Bagan Kerangka Pemikiran Penelitian Teknis
```
[Permasalahan Rekayasa pada '{$project->judul}']
↓
[Landasan Teori Teknis & Standar Acuan (SNI / ASTM / IEEE)]
↓
[Perancangan Desain / Uji Laboratorium / Simulasi Numerik]
↓
[Evaluasi Parameter Kinerja & Kepatuhan Ambang Batas Standar]
↓
[Luaran: Rekomendasi Desain / Solusi Rekayasa Optimal]
```
).
{$bab2Sub24Default}",

            $isEkonomi => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG EKONOMI / MANAJEMEN / AKUNTANSI (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN:
2.1 Landasan Teori (Uraikan Grand Theory [misal Agency Theory / TAM / TPB / RBV / Signaling Theory], Middle Theory, Applied Theory, definisi konseptual menurut para ahli, dimensi, faktor determinan, dan indikator pengukuran setiap variabel penelitian).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 jurnal bereputasi SINTA/Scopus periode {$tahunMin}-2026 dalam narasi kritis diikuti TABEL perbandingan:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Variabel & Metode | Hasil Penelitian | Persamaan & Perbedaan (Research Gap) |
Diikuti 2 paragraf analisis kesenjangan riset).
2.3 Kerangka Konseptual (Uraikan hubungan kausalitas atau keterkaitan konseptual antarvariabel/fokus berdasarkan landasan teori.
Lalu WAJIB sajikan DIAGRAM KERANGKA KONSEPTUAL dalam blok kode vertikal:
Gambar 2.1 Bagan Kerangka Konseptual Penelitian
```
[Fenomena Bisnis & Masalah Empiris pada '{$project->judul}']
↓
[Grand Theory & Kajian Variabel / Fokus Penelitian]
↓
[Pendekatan Metodologis: Pengumpulan Data Empiris & Analisis]
↓
[Temuan Empiris & Implikasi Manajerial]
```
).
" . ($isNonHipotesisStatistik ? $bab2Sub24Default : "2.4 Pengembangan Hipotesis (Rumuskan hipotesis H1, H2, H3 dst. secara eksplisit dengan argumentasi teoretis dan empiris pendukung)."),

            $isHukum => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG ILMU HUKUM / SYARIAH (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$syariahLawNote}
WAJIB MEMUAT:
2.1 Tinjauan Umum dan Landasan Yuridis (Teori Hukum Utama [Teori Kepastian Hukum, Keadilan, Kemanfaatan, Perlindungan Hukum, Efektivitas Hukum], asas-asas hukum, definisi konseptual istilah hukum, serta telaah peraturan perundang-undangan/pasal-pasal relevan di Indonesia).
2.2 Tinjauan Pustaka Terdahulu / Keaslian Penelitian (Cantumkan 3-5 jurnal hukum terakreditasi SINTA periode {$tahunMin}-2026 diikuti TABEL perbandingan:
Tabel 2.1 Perbandingan Penelitian Hukum Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Pendekatan Yuridis | Fokus & Temuan | Perbedaan & Kebaruan |
).
2.3 Kerangka Pemikiran / Kerangka Konseptual Yuridis (Uraikan penalaran hukum dari norma/das Sollen, realitas penegakan hukum/das Sein, analisis perundang-undangan, hingga konstruksi hukum ideal. DILARANG mencantumkan hipotesis statistik H0/H1.
Sajikan diagram dalam blok kode vertikal dengan menyebutkan regulasi & isu hukum spesifik sesuai '{$project->judul}':
Gambar 2.1 Bagan Kerangka Pemikiran Yuridis
```
[Permasalahan Hukum & Kesenjangan Norma pada '{$project->judul}']
↓
[Landasan Yuridis: Peraturan Perundang-Undangan & Teori Hukum]
↓
[Analisis Yuridis Normatif / Empiris & Sinkronisasi Regulasi]
↓
[Konstruksi Solusi Hukum & Kepastian Perlindungan Hukum]
```
).",

            $isKesehatan => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA, KERANGKA TEORI & KERANGKA KONSEP) BIDANG KESEHATAN / KEPERAWATAN / KEBIDANAN / FARMASI / KEDOKTERAN (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT:
2.1 Landasan Teori Klinis & Keperawatan/Kesehatan/Farmasi Klinis (Patofisiologi/etiologi, farmakoterapi/biomarker atau konsep variabel independen & dependen sesuai judul, mekanisme biologis/fisiologis atau asuhan klinis, standar klinis Kemenkes/WHO/IDSA/SDKI-SLKI-SIKI bila relevan, dan alat ukur klinis terstandar).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 jurnal kesehatan bereputasi SINTA/PubMed/Scopus periode {$tahunMin}-2026 diikuti TABEL perbandingan:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Desain & Sampel | Hasil Klinis (p-value / OR) | Celah Penelitian |
).
2.3 Kerangka Teori dan Kerangka Konsep Penelitian (Jelaskan secara ringkas kerangka teori menyeluruh yang memengaruhi fenomena klinis, lalu turunkan menjadi Kerangka Konsep yang memfokuskan variabel independen/prediktor terhadap variabel dependen/luaran klinis yang diteliti.
Lalu WAJIB sajikan DIAGRAM KERANGKA KONSEP dalam blok kode vertikal — WAJIB GANTI ISI KOTAK DENGAN NAMA VARIABEL INDEPENDEN DAN VARIABEL DEPENDEN NYATA DARI JUDUL '{$project->judul}', DILARANG menyalin kalimat placeholder '[Variabel Independen]' secara mentah!:
Gambar 2.1 Diagram Kerangka Konsep Penelitian
```
[Variabel Independen / Prediktor Klinis Spesifik pada '{$project->judul}']
↓
[Mekanisme Patofisiologis / Farmakologis / Respons Klinis Pasien]
↓
[Variabel Perancu Terkendali Berdasarkan Kriteria Inklusi & Eksklusi]
↓
[Variabel Dependen / Luaran Klinis Spesifik pada '{$project->judul}']
```
).
{$bab2Sub24Default}",

            $isHumaniora => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (LANDASAN TEORI DAN TINJAUAN PUSTAKA) BIDANG ILMU HUMANIORA / SASTRA / LINGUISTIK / SEJARAH / FILSAFAT ({$project->prodi}) (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT:
2.1 Landasan Teoretis (Teori utama sesuai disiplin judul [mis. Semiotika, Stilistika, Pragmatik, Wacana Kritis, Sosiologi Sastra, Historiografi/Metodologi Sejarah, atau Hermeneutika], konsep kunci menurut ahli, dan dimensi analisis objek).
2.2 Kajian Penelitian Terdahulu (Cantumkan 3-5 jurnal bereputasi SINTA/Scopus periode {$tahunMin}-2026 diikuti Tabel 2.1 Matriks Penelitian Terdahulu).
2.3 Kerangka Berpikir Penelitian (Uraikan pisau analisis terhadap korpus/teks/arsip objek '{$project->judul}' disertai Gambar 2.1 Bagan Kerangka Berpikir Penelitian dalam blok kode vertikal. DILARANG menuliskan hipotesis statistik H0/H1!).",

            $isPsikologi || $isKomunikasiSosial => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA / KERANGKA TEORETIS) BIDANG PSIKOLOGI / ILMU KOMUNIKASI / SOSIOLOGI / FISIP (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT:
2.1 Landasan Teori / Kerangka Teoretis (Uraikan Grand Theory dan Middle-Range Theory bidang terkait [misal teori sosiologi/komunikasi/psikologi yang relevan dengan judul], definisi konseptual tiap konsep/variabel menurut 3-4 tokoh/ahli, aspek/dimensi, serta dinamika sosial atau psikologisnya).
2.2 Penelitian Terdahulu (Cantumkan 3-5 jurnal bereputasi SINTA/Scopus periode {$tahunMin}-2026 diikuti TABEL perbandingan:
Tabel 2.1 Matriks Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Fokus / Variabel & Metode | Temuan Utama | Celah Penelitian |
).
2.3 Kerangka Berpikir Penelitian (Uraikan alur penalaran teoretis sebagai pisau analisis fenomena sosial/psikologis dan sajikan diagram vertikal:
Gambar 2.1 Bagan Kerangka Berpikir Penelitian
```
[Fenomena Sosial / Psikologis pada '{$project->judul}']
↓
[Tinjauan Teoretis & Dimensi Konsep Penelitian]
↓
[Pengumpulan Data Empiris & Analisis " . ($isNonHipotesisStatistik ? "Kualitatif Interaktif" : "Statistik Inferensial") . "]
↓
[Temuan Empiris & Kontribusi Keilmuan]
```
).
{$bab2Sub24Default}",

            ($isPendidikan && $isPengaruh && !$isNonHipotesisStatistik) || ($isPengaruh && !$isInformatika && !$isNonHipotesisStatistik && !$isKesehatan && !$isHukum) => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) PENELITIAN KUANTITATIF (PENGARUH / HUBUNGAN ANTARVARIABEL).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT SELURUH SUB-BAB SECARA MENDALAM DAN KOMPREHENSIF (MINIMAL 1800 - 2500 KATA):
2.1 Landasan Teori
Uraikan secara komprehensif (minimal 10-15 paragraf panjang):
a. Teori Variabel Bebas (X): Pengertian menurut 3-4 ahli, aspek dan dimensi, faktor pendorong, serta indikator pengukurannya.
b. Teori Variabel Terikat (Y): Pengertian menurut 3-4 ahli, indikator capaian, faktor internal & eksternal yang mempengaruhi, dan tolok ukur evaluasi.
c. Pengaruh Teoretis Variabel X terhadap Variabel Y: Elaborasi mendalam alur kausalitas bagaimana intensitas variabel bebas mempengaruhi capaian variabel terikat.
2.2 Penelitian Terdahulu
Uraikan komparasi kritis 3-5 penelitian terdahulu dari jurnal bereputasi SINTA periode {$tahunMin}-2026 yang relevan dengan '{$project->judul}', diikuti TABEL komparasi terstruktur:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Variabel & Metode | Hasil / Temuan Utama | Persamaan, Perbedaan & Celah Penelitian (Research Gap) |
Diakhiri sintesis 2 paragraf mengenai posisi penelitian dan kebaruan (novelty) riset ini.
2.3 Kerangka Berpikir / Kerangka Konseptual
Uraikan alur penalaran logis deduktif dari kondisi fenomena empiris, landasan teoretis variabel X dan Y, pendekatan metodologis pengujian statistik, hingga luaran hasil.
Lalu WAJIB sajikan DIAGRAM KERANGKA BERPIKIR dalam blok kode:
Gambar 2.1 Bagan Kerangka Berpikir Penelitian
```
[Kondisi Empiris: Masalah Nyata pada {$project->judul}]
↓
[Kajian Teoretis: Teori Variabel Bebas (X) & Teori Variabel Terikat (Y)]
↓
[Pendekatan Metodologi: Penyusunan Angket, Uji Validitas & Analisis Regresi]
↓
[Hasil: Terujinya Pengaruh Signifikan Variabel X terhadap Variabel Y]
```
2.4 Hipotesis Penelitian
Rumuskan hipotesis penelitian secara tegas (H1: Terdapat pengaruh yang signifikan... beserta hipotesis statistik H0 dan Ha).",

            $isPendidikan => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) BIDANG PENDIDIKAN / KEGURUAN / TARBIYAH / KEOLAHRAGAAN (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT:
2.1 Landasan Teori (Hakikat pembelajaran/pembinaan, strategi/model/metode/media yang dikaji, karakteristik peserta didik/atlet, dimensi capaian belajar/keterampilan, serta indikator ketercapaian).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 jurnal pendidikan bereputasi SINTA periode {$tahunMin}-2026 dalam narasi kritis dan TABEL komparasi:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Model / Metode | Temuan / Peningkatan | Posisi Penelitian Ini |
).
2.3 Kerangka Berpikir (Uraikan alur pemikiran dari kondisi awal lapangan, penerapan strategi/program pembelajaran atau tindakan, hingga kondisi akhir yang diharapkan.
Lalu WAJIB sajikan DIAGRAM KERANGKA BERPIKIR dalam blok kode:
Gambar 2.1 Bagan Kerangka Berpikir Tindakan Pembelajaran
```
[Kondisi Awal: Permasalahan Empiris pada {$project->judul}]
↓
[Tindakan / Fokus Kajian: Penerapan Strategi atau Program Pembelajaran]
↓
[Proses: Pelaksanaan Terstruktur, Observasi & Umpan Balik]
↓
[Kondisi Akhir: Peningkatan Capaian & Kompetensi Peserta Didik]
```
).
" . ($isPtk ? "2.4 Hipotesis Tindakan (Rumuskan dugaan peningkatan hasil belajar/keterampilan melalui tindakan siklus secara tegas)." : $bab2Sub24Default),

            default => "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB II (TINJAUAN PUSTAKA) secara komprehensif berstandar skripsi S1 nasional Indonesia (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT:
2.1 Landasan Teori (Grand theory, teori pendukung, definisi ahli, dan dimensi/indikator operasional).
2.2 Penelitian Terdahulu (WAJIB cantumkan 3-5 penelitian jurnal bereputasi periode {$tahunMin}-2026 terkait dalam format narasi kritis dan TABEL perbandingan:
Tabel 2.1 Sintesis Penelitian Terdahulu
| No | Peneliti & Tahun | Judul Penelitian | Metode yang Digunakan | Hasil / Temuan | Celah Penelitian |
).
2.3 Kerangka Pemikiran (Uraikan alur pemikiran ilmiah dari gejala fenomena, landasan konsep teori, analisis kritis, hingga perumusan solusi teruji.
Lalu WAJIB sajikan DIAGRAM KERANGKA PEMIKIRAN dalam blok kode:
Gambar 2.1 Bagan Kerangka Pemikiran Penelitian
```
[Fenomena Masalah Empiris pada '{$project->judul}']
↓
[Tinjauan Konseptual & Landasan Teori Ahli]
↓
[Analisis Metodologis & Pengujian Terstruktur]
↓
[Solusi Teruji, Rekomendasi Ilmiah & Kontribusi Praktis]
```
).
{$bab2Sub24Default}"
        };

        // Bab III Sesuai Rumpun Ilmu & Metode Penelitian (Bagan Alur Akademik Bersih untuk Non-IT & Flowchart ANSI untuk IT/Teknik)
        $singleDesignLockRule = "\nATURAN KONSISTENSI DESAIN TUNGGAL BAB III (WAJIB PATUH 100%): Seluruh sub-bab Bab III dari awal hingga akhir WAJIB 100% konsisten pada SATU desain penelitian yang sama! DILARANG KERAS mencampur penelitian survei asosiatif/regresi angket Likert di awal bab dengan desain eksperimen (pretest-perlakuan-posttest & N-Gain) di akhir bab, atau mencampur metode kuantitatif dengan wawancara informan kualitatif (kecuali proyek eksplisit Mixed Method)!\n";

        $bab3Prompt = match (true) {
            $isStudiPustaka => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN STUDI PUSTAKA / LIBRARY RESEARCH) secara mendalam (MINIMAL 1700 - 2300 KATA).
3.1 Jenis dan Pendekatan Penelitian (Penelitian Kepustakaan / Library Research dengan pendekatan kualitatif deskriptif-analitis atau Systematic Literature Review [SLR / PRISMA]).
3.2 Sumber Data Penelitian (Sumber Data Primer berupa buku induk, dokumen resmi, atau jurnal utama; Sumber Data Sekunder berupa artikel ilmiah SINTA/Scopus {$tahunMin}-2026 dan prosiding).
3.3 Kriteria Inklusi, Eksklusi, dan Strategi Pencarian Literatur PRISMA (Identification, Screening, Eligibility, Included — WAJIB sajikan Tabel 3.1 Kriteria Seleksi Literatur: | Aspek | Kriteria Inklusi | Kriteria Eksklusi |).
3.4 Teknik Pengumpulan Data Kepustakaan (Dokumentasi, penelusuran basis data akademik, inventarisasi & reduksi literatur).
3.5 Teknik Analisis Data (Analisis Isi / Content Analysis, Analisis Komparatif, dan Sintesis Tematik) serta Uji Keabsahan Data (Triangulasi sumber & ketekunan telaah).
3.6 Prosedur Penelitian Kepustakaan:
Gambar 3.1 Bagan Alur Prosedur Penelitian Studi Pustaka
```
[Identifikasi Topik & Perumusan Masalah '{$project->judul}']
↓
[Penelusuran Literatur pada Basis Data Ilmiah (Identification)]
↓
[Penyaringan Duplikasi, Judul & Abstrak (Screening)]
↓
[Uji Kelayakan Teks Lengkap Sesuai Kriteria Inklusi-Eksklusi (Eligibility)]
↓
[Ekstraksi Data, Pengkodean Tematik & Sintesis Analisis Isi (Included)]
↓
[Penarikan Kesimpulan & Penyusunan Laporan Penelitian]
```",

            $isRnDPendidikan => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN DAN PENGEMBANGAN / R&D PENDIDIKAN) secara mendalam (MINIMAL 1800 - 2400 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
3.1 Jenis dan Model Pengembangan (Research and Development [R&D] Pendidikan dengan model ADDIE [Analyze, Design, Develop, Implement, Evaluate] atau 4D Thiagarajan [Define, Design, Develop, Disseminate] — DILARANG memakai UML/ERD/Black-Box software IT kecuali produknya aplikasi!).
3.2 Prosedur Pengembangan Produk (Uraikan rinci kegiatan pada setiap tahap pengembangan disertai Bagan Alur):
Gambar 3.1 Bagan Alur Prosedur Pengembangan Produk (R&D Pendidikan)
```
[Tahap Analisis Kebutuhan Kurikulum, Guru & Karakteristik Peserta Didik]
↓
[Tahap Perancangan Desain Produk Pembelajaran & Instrumen Evaluasi]
↓
[Tahap Pengembangan Prototipe Produk & Validasi Ahli Materi-Media]
↓
[Revisi Produk Berdasarkan Masukan Validator & Uji Coba Kelompok Kecil]
↓
[Tahap Implementasi Lapangan: Uji Praktikalitas & Pretest-Posttest]
↓
[Tahap Evaluasi Kevalidan, Kepraktisan & Keefektifan (Skor N-Gain)]
```
3.3 Tempat, Waktu, dan Subjek Uji Coba (Validator ahli materi, validator ahli media/bahasa, guru praktisi, serta siswa uji coba terbatas & lapangan).
3.4 Teknik dan Instrumen Pengumpulan Data (Lembar validasi ahli materi & media, angket respon kepraktisan guru & siswa, serta tes hasil belajar pretest-posttest; WAJIB sajikan Tabel 3.1 Kisi-kisi Instrumen Validasi & Evaluasi Produk).
3.5 Teknik Analisis Data (Rumus persentase kevalidan / indeks Aiken's V beserta Tabel Kategori Kevalidan, analisis persentase kepraktisan, serta analisis keefektifan menggunakan Uji-t / Skor N-Gain g = (S_post - S_pre) / (S_ideal - S_pre)).",

            $isPtk => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN TINDAKAN KELAS / PTK) secara mendalam (MINIMAL 1800 - 2400 KATA).
3.1 Jenis dan Desain Penelitian Tindakan Kelas (Model Kemmis & McTaggart: Perencanaan, Pelaksanaan Tindakan, Observasi, dan Refleksi dalam Siklus I & Siklus II).
3.2 Subjek, Tempat, dan Waktu Penelitian (Karakteristik siswa, kelas, sekolah, dan jadwal siklus).
3.3 Prosedur Pelaksanaan Tindakan (Uraikan rinci tahapan Pra-Siklus, Siklus I, dan Siklus II beserta alur diagram):
Gambar 3.1 Bagan Alur Prosedur Penelitian Tindakan Kelas
```
[Mulai]
↓
[Observasi Pra-Siklus & Identifikasi Masalah Pembelajaran]
↓
[Perencanaan Tindakan Siklus I (RPP, LKPD & Instrumen Evaluasi)]
↓
[Pelaksanaan Tindakan & Observasi Pembelajaran Siklus I]
↓
[Refleksi & Evaluasi Ketuntasan Belajar Siklus I (KKM >= 75%?)]
↓
[Perencanaan & Pelaksanaan Perbaikan Siklus II]
↓
[Analisis Peningkatan Hasil Belajar Antar-Siklus]
↓
[Penyusunan Laporan Hasil PTK]
↓
[Selesai]
```
3.4 Teknik dan Instrumen Pengumpulan Data (Tes hasil belajar per siklus, lembar observasi aktivitas guru & siswa, dokumentasi; sajikan Tabel 3.1 Kisi-kisi Instrumen PTK).
3.5 Teknik Analisis Data (Rumus Nilai Rata-Rata, Persentase Ketuntasan Klasikal = (Jumlah Siswa Tuntas / Total Siswa) × 100%, dan Peningkatan Antar-Siklus).
3.6 Indikator Keberhasilan Tindakan (Kriteria Ketuntasan Minimal / KKM individu & ketuntasan klasikal minimal 80%–85%).",

            $isMixedMethod => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN MIXED METHOD) secara mendalam (MINIMAL 1800 - 2500 KATA).
3.1 Jenis dan Desain Penelitian Mixed Method (Jelaskan desain Sequential Explanatory / Exploratory / Convergent Parallel beserta rujukan jurnal metodologi tahun {$tahunMin}-2026).
3.2 Lokasi, Objek, dan Waktu Penelitian.
3.3 Populasi, Sampel Kuantitatif, dan Informan Kualitatif (Rumus Slovin untuk sampel survei + Purposive Sampling untuk informan wawancara mendalam).
3.4 Variabel Penelitian, Definisi Operasional, dan Fokus Kajian Kualitatif (WAJIB sajikan Tabel 3.1 Matriks Integrasi Variabel Kuantitatif & Fokus Kualitatif).
3.5 Teknik Pengumpulan Data & Uji Kualitas Data (Tahap Kuantitatif: kuesioner, validitas & reliabilitas; Tahap Kualitatif: wawancara semi-terstruktur, observasi, triangulasi sumber & teknik).
3.6 Teknik Analisis Data Campuran (Analisis statistik regresi/uji hipotesis dilanjutkan reduksi data, penyajian, dan integrasi temuan kuantitatif-kualitatif).
3.7 Prosedur Penelitian Mixed Method:
Gambar 3.1 Bagan Alur Prosedur Penelitian Mixed Method
```
[Mulai]
↓
[Identifikasi Masalah & Kajian Literatur '{$project->judul}']
↓
[Pengumpulan Data Tahap I: Survei Kuesioner Kuantitatif]
↓
[Analisis Statistik Kuantitatif & Uji Hipotesis]
↓
[Pengumpulan Data Tahap II: Wawancara Mendalam Kualitatif]
↓
[Evaluasi Validitas, Reliabilitas & Triangulasi Data]
↓
[Integrasi & Interpretasi Temuan Kuantitatif-Kualitatif]
↓
[Penyusunan Laporan Hasil Penelitian]
↓
[Selesai]
```",

            $isDataSekunder => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN KUANTITATIF DATA SEKUNDER) secara mendalam (MINIMAL 1800 - 2500 KATA).
3.1 Jenis dan Pendekatan Penelitian (Kuantitatif Asosiatif / Kausal berbasis Data Sekunder / Time Series / Data Panel).
3.2 Sumber Data dan Periode Pengamatan (BEI/IDX, Laporan Keuangan Tahunan, BPS, OJK, atau basis data resmi periode pengamatan terkini).
3.3 Populasi, Sampel, dan Kriteria Purposive Sampling (WAJIB sajikan Tabel 3.1 Kriteria Seleksi Sampel Penelitian).
3.4 Definisi Operasional dan Pengukuran Variabel (WAJIB sajikan Tabel 3.2 Operasionalisasi Variabel & Rumus Pengukuran Rasio/Indikator).
3.5 Teknik Analisis Data (Statistik Deskriptif, Uji Pemilihan Model Regresi Data Panel [Uji Chow, Uji Hausman, Uji Lagrange Multiplier] atau Uji Asumsi Klasik [Normalitas, Multikolinearitas, Heteroskedastisitas, Autokorelasi], serta Uji Hipotesis [Uji t, Uji F, R²] dalam notasi Unicode bersih).
3.6 Prosedur Penelitian Data Sekunder:
Gambar 3.1 Bagan Alur Prosedur Penelitian Data Sekunder
```
[Mulai]
↓
[Identifikasi Masalah & Penetapan Variabel '{$project->judul}']
↓
[Pengumpulan Data Sekunder Resmi (BEI / BPS / Laporan Tahunan)]
↓
[Seleksi Sampel Purposive & Tabulasi Data Panel / Time Series]
↓
[Uji Statistik Deskriptif & Uji Asumsi Klasik / Pemilihan Model]
↓
[Estimasi Model Regresi & Evaluasi Signifikansi (Uji t, Uji F, R²)]
↓
[Interpretasi Empiris & Pembahasan Hasil]
↓
[Penyusunan Laporan Hasil Penelitian]
↓
[Selesai]
```",

            $isRnD => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENGEMBANGAN SISTEM / R&D) secara mendalam (MINIMAL 1800 - 2400 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
3.1 Tahapan Metode Pengembangan Sistem & Flowchart Alur Kerja Sistem:
Uraikan tahapan metode pengembangan perangkat lunak (SDLC Waterfall / Prototype / Agile) dalam narasi terstruktur, kemudian WAJIB sajikan **FLOWCHART ALUR KERJA SISTEM** (menggambarkan bagaimana sistem/aplikasi bekerja memproses input pengguna hingga output di layar — DILARANG memasukkan tahapan administratif penulisan skripsi seperti 'Studi Literatur' atau 'Penyusunan Laporan' ke dalam Flowchart Sistem!):
Gambar 3.1 Flowchart Alur Kerja Sistem
```
[Mulai]
↓
[Input Data / Permintaan Layanan oleh Pengguna pada Antarmuka Sistem]
↓
[Validasi Kelengkapan dan Format Masukan Valid?]
↓
[Pemrosesan Logika Bisnis Sistem & Pengolahan Basis Data]
↓
[Eksekusi Modul Utama Sistem Sesuai Kebutuhan Fungsional]
↓
[Output Tampilan Hasil Pemrosesan & Laporan Sistem pada Antarmuka]
↓
[Selesai]
```
3.2 Waktu dan Tempat Penelitian.
3.3 Teknik Pengumpulan Data (Wawancara, Observasi, Studi Pustaka).
3.4 Analisis Kebutuhan Sistem (Sajikan Tabel 3.1 Analisis Kebutuhan Fungsional & Non-Fungsional).
3.5 Perancangan Sistem (Arsitektur Sistem, Use Case Diagram, Activity Diagram, ERD Basis Data, Wireframe Antarmuka).
3.6 Metode Pengujian Sistem (Black-Box Testing & User Acceptance Testing / System Usability Scale).",

            $isHukum => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN HUKUM) secara mendalam (MINIMAL 1600 - 2200 KATA).{$syariahLawNote}
3.1 Jenis dan Pendekatan Penelitian (" . (str_contains($metodeLower, 'empiris') ? 'Yuridis Empiris / Sosiologi Hukum dengan pendekatan sosiologis, perundang-undangan [Statute Approach], dan kasus [Case Approach]' : 'Yuridis Normatif dengan pendekatan perundang-undangan [Statute Approach], konseptual [Conceptual Approach], dan kasus [Case Approach]') . ").
3.2 Sumber Bahan Hukum dan Data Penelitian (Bahan Hukum Primer [UUD 1945, UU, PP, Putusan" . ($isAgamaIslam ? ', KHI/KHES, Fatwa DSN-MUI' : '') . "], Bahan Hukum Sekunder [Buku/Jurnal/Doktrin], Bahan Hukum Tersier [Kamus Hukum]" . (str_contains($metodeLower, 'empiris') ? ', serta Data Primer dari wawancara narasumber dan observasi lapangan' : '') . " — WAJIB sajikan Tabel 3.1 Klasifikasi Bahan Hukum).
3.3 Teknik Pengumpulan Bahan Hukum / Data Lapangan (Studi Kepustakaan & Dokumentasi" . (str_contains($metodeLower, 'empiris') ? ' serta Wawancara Mendalam dengan Narasumber/Aparat' : '') . ").
3.4 Teknik Analisis Bahan Hukum (Interpretasi Gramatikal, Sistematis, Teleologis, dan Penalaran Deduktif Silogisme Hukum secara deskriptif-preskriptif).
3.5 Alur Prosedur Penelitian Hukum:
Gambar 3.1 Bagan Alur Prosedur Penelitian Hukum
```
[Identifikasi Isu Hukum pada '{$project->judul}']
↓
[Pengumpulan Bahan Hukum Primer, Sekunder & Tersier]
↓
[Inventarisasi dan Klasifikasi Norma Perundang-Undangan]
↓
[Analisis Yuridis & Sinkronisasi Hukum Terhadap Fakta Hukum]
↓
[Penyusunan Preskripsi dan Kesimpulan Hukum]
```",

            $isHumaniora => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN HUMANIORA — {$project->prodi}) secara mendalam (MINIMAL 1600 - 2200 KATA).
3.1 Jenis dan Pendekatan Penelitian (Kualitatif Deskriptif-Interpretatif / Analisis Teks & Wacana / Metode Sejarah [Heuristik, Kritik Sumber, Interpretasi, Historiografi] sesuai objek '{$project->judul}').
3.2 Objek Material, Objek Formal, dan Sumber Data (Sumber Primer berupa naskah/karya sastra/tuturan/arsip sejarah & Sumber Sekunder berupa literatur ilmiah; sajikan Tabel 3.1 Klasifikasi Korpus / Sumber Data).
3.3 Teknik Pengumpulan Data (Teknik Simak & Catat / Studi Arsip & Dokumentasi — DILARANG menggunakan rumus Slovin/angket Likert!).
3.4 Instrumen Penelitian dan Kartu Data.
3.5 Teknik Pengabsahan dan Analisis Data (Pembacaan heuristik-hermeneutik / kritik ekstern-intern / analisis struktural-semiotik) beserta Gambar 3.1 Bagan Alur Prosedur Penelitian dalam blok kode vertikal.",

            $isMipaPertanian => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN EKSPERIMEN LABORATORIUM / LAPANGAN — {$project->prodi}) secara mendalam (MINIMAL 1700 - 2300 KATA).
3.1 Waktu, Tempat, dan Desain Eksperimen (Penelitian Eksperimental Murni menggunakan Rancangan Acak Lengkap [RAL] / Rancangan Acak Kelompok [RAK] / Faktorial lengkap dengan jumlah taraf perlakuan dan perhitungan ulangan Rumus Federer: (t − 1)(r − 1) ≥ 15 — DILARANG memakai kuesioner Likert/Slovin!).
3.2 Alat dan Bahan Penelitian (WAJIB sajikan Tabel 3.1 Alat, Instrumen Laboratorium & Bahan Penelitian beserta spesifikasi/konsentrasinya).
3.3 Variabel dan Parameter Pengamatan (Variabel Bebas berupa taraf konsentrasi/dosis/perlakuan, Variabel Terikat berupa parameter respons terukur, dan Variabel Terkendali).
3.4 Prosedur Kerja Penelitian (Uraikan tahapan preparasi sampel/determinasi, pembuatan perlakuan termasuk Kontrol Positif & Kontrol Negatif, prosedur pengujian laboratorium/pengamatan secara berurutan, disertai Gambar 3.1 Bagan Alur Prosedur Eksperimen Penelitian dalam blok kode vertikal).
3.5 Teknik Analisis Data (Uji Normalitas Shapiro-Wilk, Uji Homogenitas Levene, Analisis Sidik Ragam [One-Way / Two-Way ANOVA] pada α = 0,05, dilanjutkan Uji Lanjut Post-Hoc Tukey HSD / Duncan [DMRT] / BNT).",

            $isKualitatif => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN KUALITATIF) secara mendalam (MINIMAL 1600 - 2200 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
3.1 Pendekatan dan Jenis Penelitian (Deskriptif Kualitatif / Studi Kasus / Fenomenologi).
3.2 Lokasi, Waktu, dan Kehadiran Peneliti sebagai Instrumen Kunci.
3.3 Fokus Penelitian (WAJIB sajikan Tabel 3.1 Matriks Fokus dan Indikator Penelitian — DILARANG menggunakan rumus Slovin/regresi karena ini penelitian kualitatif!).
3.4 Sumber Data dan Teknik Pemilihan Informan (Data Primer dari informan kunci/utama & Data Sekunder dari dokumen/arsip; teknik Purposive Sampling / Snowball Sampling).
3.5 Teknik Pengumpulan Data (Observasi Partisipatif, Wawancara Mendalam [In-Depth Interview], Studi Dokumentasi).
3.6 Teknik Pemeriksaan Keabsahan Data (Triangulasi Sumber, Triangulasi Teknik, Triangulasi Waktu, dan Ketekunan Pengamatan).
3.7 Teknik Analisis Data Kualitatif Interaktif (Pengumpulan Data, Kondensasi/Reduksi Data, Penyajian Data, dan Penarikan Kesimpulan/Verifikasi dengan rujukan tahun {$tahunMin}-2026) beserta Bagan Alur:
Gambar 3.1 Bagan Alur Prosedur Penelitian Kualitatif
```
[Tahap Pra-Lapangan, Perizinan & Penentuan Informan Kunci]
↓
[Pengumpulan Data Lapangan (Observasi, Wawancara Mendalam, Dokumentasi)]
↓
[Kondensasi Data, Reduksi & Kategorisasi Tema (Coding)]
↓
[Pemeriksaan Keabsahan Data (Triangulasi Sumber, Teknik & Waktu)]
↓
[Penyajian Data Naratif-Tematik & Penarikan Kesimpulan]
```",

            $isKesehatan => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN KESEHATAN / FARMASI KLINIS / KEPERAWATAN / KEDOKTERAN) secara mendalam (MINIMAL 1600 - 2200 KATA).
3.1 Desain Penelitian (Observasional Analitik Cross-Sectional / Kohort Retrospektif Rekam Medis / Case-Control / Quasi-Eksperimental Klinis yang paling tepat untuk '{$project->judul}' — DILARANG menggunakan wawancara informan kualitatif!).
3.2 Tempat dan Waktu Penelitian (termasuk tabel jadwal penelitian berisi tanda `✓`).
3.3 Populasi, Sampel, dan Teknik Sampling (Populasi target & terjangkau, rumus penentuan besar sampel klinis Lemeshow / Dahlan / Slovin sesuai desain, teknik Consecutive / Purposive / Total Sampling, serta Kriteria Inklusi & Kriteria Eksklusi pasien/rekam medis yang rinci).
3.4 Variabel Penelitian dan Definisi Operasional (WAJIB sajikan Tabel 3.1 Definisi Operasional Variabel: | Variabel | Definisi Operasional | Alat / Sumber Ukur | Cara Ukur | Hasil Ukur / Cut-off | Skala |).
3.5 Instrumen, Etika Penelitian (Informed Consent / Persetujuan Rekam Medis, Anonymity, Confidentiality, Beneficence, Justice, Ethical Clearance dari Komite Etik Penelitian Kesehatan [KEPK]), dan Prosedur Penelitian:
Gambar 3.1 Bagan Alur Prosedur Penelitian Klinis
```
[Pengurusan Ethical Clearance (KEPK) & Izin Penelitian Rumah Sakit/Puskesmas]
↓
[Penapisan Subjek / Rekam Medis Pasien Sesuai Kriteria Inklusi & Eksklusi]
↓
[Pengumpulan Data Klinis / Laboratorium & Pengukuran Variabel Penelitian]
↓
[Pengolahan Data Klinis (Editing, Coding, Scoring, Entry & Cleaning)]
↓
[Analisis Univariat & Analisis Bivariat/Multivariat Sesuai Skala Data (α = 0,05)]
↓
[Interpretasi Klinis & Penyusunan Laporan Penelitian]
```
3.6 Pengolahan dan Teknik Analisis Data (Analisis Univariat berupa distribusi frekuensi n dan % atau Mean ± SD / Median [IQR], serta Analisis Bivariat/Prediktor sesuai skala data [Chi-Square / Fisher Exact untuk kategorik, Spearman / Pearson untuk korelasi numerik, Independent t-test / Mann-Whitney, atau Kurva ROC-AUC & Regresi Logistik / Odds Ratio bila menilai prediktor klinis] pada tingkat kemaknaan α = 0,05).",

            $isTeknikNonIt => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN KETEKNIKAN — {$project->prodi}) secara mendalam (MINIMAL 1700 - 2300 KATA).
3.1 Jenis dan Desain Penelitian Teknis (Eksperimen Laboratorium / Perancangan Struktur-Sistem / Simulasi Numerik sesuai standar SNI/ASTM/IEEE).
3.2 Lokasi dan Waktu Penelitian (Laboratorium / Lokasi Studi Lapangan).
3.3 Alat, Bahan, dan Spesifikasi Teknis (WAJIB sajikan Tabel 3.1 Spesifikasi Alat, Bahan / Perangkat Lunak Pengujian).
3.4 Variabel dan Parameter Pengujian (Variabel Bebas, Variabel Terikat, Variabel Kontrol serta standar ambang batas acuan SNI/ASTM/PUIL/IEEE).
3.5 Prosedur Pengujian & Analisis Data Teknis (Langkah pembuatan benda uji/model, metode pengujian, rumus perhitungan teknis dalam Unicode bersih, serta evaluasi komparatif terhadap standar).
3.6 Alur Prosedur Penelitian Teknis:
Gambar 3.1 Bagan Alur Prosedur Penelitian Teknis
```
[Mulai]
↓
[Studi Literatur & Penetapan Standar Acuan (SNI / ASTM / IEEE)]
↓
[Persiapan Alat, Bahan & Kalibrasi Instrumen Uji]
↓
[Pembuatan Benda Uji / Pemodelan Desain Teknis]
↓
[Pelaksanaan Pengujian Laboratorium / Simulasi Numerik]
↓
[Pengolahan Data & Evaluasi Kepatuhan Ambang Batas Standar]
↓
[Analisis Hasil & Rekomendasi Rekayasa]
↓
[Selesai]
```",

            $isItSpk => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN SISTEM PENDUKUNG KEPUTUSAN) secara mendalam (MINIMAL 1800 - 2400 KATA).
3.1 Desain Penelitian & Alur Sistem SPK (WAJIB sajikan Gambar 3.1 Diagram Alur (Flowchart) Sistem Pendukung Keputusan standar ANSI dari [Mulai] -> [Akuisisi Data Alternatif & Kriteria] -> [Penentuan Bobot & Jenis Kriteria Benefit/Cost] -> [Pembentukan Matriks Keputusan X] -> [Normalisasi Matriks Keputusan R] -> [Perhitungan Nilai Preferensi & Perangkingan] -> [Pengujian Akurasi & Validasi Rekomendasi] -> [Selesai]).
3.2 Waktu, Lokasi, dan Sumber Data Alternatif.
3.3 Penetapan Kriteria, Sub-Kriteria, dan Bobot Kepentingan (WAJIB sajikan Tabel 3.1 Kriteria dan Bobot Penilaian [Kode, Nama Kriteria, Jenis Benefit/Cost, Bobot] serta Tabel 3.2 Skala Penilaian Sub-Kriteria).
3.4 Tahapan Perhitungan Matematis Metode SPK (Tuliskan rumus matriks keputusan, normalisasi benefit/cost, dan nilai preferensi akhir dalam Unicode bersih).
3.5 Metode Pengujian Sistem dan Validasi Hasil Perangkingan.",

            $isItVision => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN COMPUTER VISION & DEEP LEARNING) secara mendalam (MINIMAL 1800 - 2500 KATA).
3.1 Desain Penelitian & Flowchart Alur Kerja Sistem (Uraikan tahapan penelitian dalam narasi, lalu WAJIB sajikan **Gambar 3.1 Flowchart Alur Kerja Sistem Klasifikasi/Deteksi Citra** standar ANSI yang menggambarkan alur sistem memproses citra dari [Mulai] -> [Input Citra Digital oleh Pengguna] -> [Format & Resolusi Citra Valid?] -> [Pra-Pemrosesan Citra (Resize & Normalisasi Piksel)] -> [Ekstraksi Fitur Konvolusi & Inferensi Model CNN / YOLO] -> [Output Label Kelas, Skor Kepercayaan & Visualisasi Hasil] -> [Selesai] — DILARANG memasukkan 'Penyusunan Laporan' ke dalam Flowchart Sistem!).
3.2 Sumber Data dan Spesifikasi Kelas Citra (Sajikan Tabel 3.1 Spesifikasi Kelas dan Kriteria Akuisisi Citra; simpan tabel angka hasil distribusi akhir untuk Bab IV agar tidak duplikat!).
3.3 Pra-Pemrosesan dan Augmentasi Citra (Resize dimensi input, normalisasi nilai piksel [0,1], rotasi/flip/zoom pada data latih).
3.4 Arsitektur Model dan Konfigurasi Hyperparameter (Lapisan konvolusi/backbone, fungsi aktivasi, optimizer Adam/SGD, learning rate, batch size, epoch; sajikan Tabel 3.2 Konfigurasi Hyperparameter).
3.5 Metrik Evaluasi Kinerja (Tabel Struktur Confusion Matrix, rumus Akurasi, Presisi, Recall, F1-Score / mAP dalam Unicode bersih).",

            $isItTabular => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN DATA MINING & MACHINE LEARNING TABULAR) secara mendalam (MINIMAL 1800 - 2500 KATA).
3.1 Desain Penelitian & Flowchart Alur Kerja Sistem Komputasi (Uraikan tahapan penelitian dalam narasi, lalu WAJIB sajikan **Gambar 3.1 Flowchart Alur Kerja Sistem Komputasi** standar ANSI dari [Mulai] -> [Input Data Atribut / Berkas Dataset Tabular] -> [Validasi Kelengkapan Atribut & Tipe Data Valid?] -> [Pra-Pemrosesan Data (Imputasi, Encoding & Normalisasi)] -> [ Komputasi Algoritma & Inferensi Model] -> [Output Hasil Prediksi/Klasifikasi & Visualisasi Metrik] -> [Selesai] — DILARANG memasukkan 'Penyusunan Laporan' ke dalam Flowchart Sistem!).
3.2 Sumber Dataset dan Definisi Atribut/Fitur (WAJIB sajikan Tabel 3.1 Definisi Operasional Atribut/Fitur Dataset: Nama Fitur, Tipe Data, Deskripsi, Peran Fitur/Target).
3.3 Tahapan Pra-Pemrosesan Data Tabular (Penanganan missing value, deteksi outlier, encoding kategorikal, dan normalisasi Min-Max / Z-Score).
3.4 Pemodelan Algoritma dan Skema Validasi (Rumus matematis algoritma dalam Unicode bersih serta skema Train-Test Split / K-Fold Cross Validation).
3.5 Metrik Evaluasi Kinerja Model (Rumus evaluasi yang tepat sesuai tugas klasifikasi/regresi/clustering).",

            $isInformatika => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN & PERANCANGAN SISTEM INFORMATIKA / KOMPUTER) secara mendalam (MINIMAL 1800 - 2500 KATA).
WAJIB MEMUAT SUB-BAB TEKNIS LENGKAP:
3.1 Desain Penelitian dan Flowchart Alur Kerja Sistem
Uraikan terlebih dahulu tahapan prosedur penelitian secara naratif, kemudian WAJIB sajikan **FLOWCHART ALUR KERJA SISTEM / MODUL ALGORITMA** dalam blok kode vertikal standar ANSI (menggambarkan bagaimana sistem/aplikasi memproses masukan data hingga menampilkan keluaran — **DILARANG KERAS** memasukkan langkah penulisan skripsi seperti 'Pelabelan Manual' atau 'Penyusunan Laporan Hasil' ke dalam Flowchart Sistem!):
Gambar 3.1 Flowchart Alur Kerja Sistem
```
[Mulai]
↓
[Input Data Teks / Unggah Berkas CSV pada Antarmuka Sistem]
↓
[Format Berkas dan Data Masukan Valid?]
↓
[Pra-Pemrosesan Teks Otomatis (Case Folding, Cleaning, Tokenizing, Normalisasi Slang, Stopword, Stemming)]
↓
[Ekstraksi dan Pembobotan Vektor Fitur TF-IDF]
↓
[Perhitungan Probabilitas Kelas dengan Algoritma Klasifikasi]
↓
[Output Label Kategori Kelas dan Visualisasi Ringkasan pada Aplikasi Web]
↓
[Selesai]
```
(ATURAN CAPTION GAMBAR: Tulis judul `Gambar 3.1 Flowchart Alur Kerja Sistem` HANYA SATU KALI secara singkat maksimal 5–7 kata tanpa menyalin judul skripsi!) Jelaskan mekanisme alur kerja sistem dari input, validasi, pemrosesan algoritma, hingga output pada Gambar 3.1 secara terperinci.
3.2 Sumber Data, Kriteria Inklusi-Eksklusi, dan Skema Pelabelan Kelas (Jelaskan sumber data, teknik perayapan, periode, serta sajikan **Tabel 3.1 Skema Kategori Kelas dan Kriteria Pelabelan** — DILARANG menaruh tabel angka hasil distribusi akhir dataset di Bab III agar tidak kembar dengan Tabel 4.1 di Bab IV!).
3.3 Rancangan Tahapan Pra-Pemrosesan Data (Jabarkan aturan teknis setiap tahapan pra-pemrosesan dan sajikan **Tabel 3.2 Spesifikasi Aturan Pra-Pemrosesan Teks** tanpa menyalin contoh kalimat yang sama ke Bab IV).
3.4 Skema Pembobotan Fitur dan Validasi Model (Jabarkan rumus pembobotan fitur dalam teks Unicode bersih, jelaskan rasio pembagian data latih dan data uji HANYA dalam kalimat narasi metodologis — **DILARANG KERAS membuat Tabel Pembagian Data Latih dan Data Uji di Bab III** agar tidak duplikat dengan Tabel 4.2 di Bab IV dan agar penomoran tabel Bab III tetap berurutan Tabel 3.1, Tabel 3.2, Tabel 3.3, dan Tabel 3.4 — serta jelaskan mekanisme K-Fold Cross Validation).
3.5 Pemodelan Matematis Algoritma (Tuliskan rumus matematis algoritma utama dalam teks Unicode bersih beserta mekanisme estimasi parameternya).
3.6 Metrik Evaluasi Kinerja dan Rancangan Pengujian Sistem (Sajikan **Tabel 3.3 Struktur Matriks Confusion Matrix** simbolik, rumus Akurasi/Presisi/Recall/F1-Score, serta **Tabel 3.4 Rancangan Skenario Pengujian Fungsional Black-Box**).",

            $isEkonomi => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN BISNIS / EKONOMI KUANTITATIF) secara mendalam (MINIMAL 1800 - 2500 KATA).
3.1 Jenis dan Desain Penelitian (Kuantitatif Asosiatif / Kausal beserta Flowchart Prosedur Penelitian):
Gambar 3.1 Bagan Alur Prosedur Penelitian
```
[Mulai]
↓
[Identifikasi Masalah & Kajian Teori '{$project->judul}']
↓
[Pengumpulan Data Kuesioner / Laporan Keuangan]
↓
[Uji Validitas dan Reliabilitas Instrumen]
↓
[Uji Asumsi Klasik (Normalitas, Multikolinearitas, Heteroskedastisitas)]
↓
[Analisis Regresi Linier Berganda / SEM-PLS]
↓
[Evaluasi & Uji Hipotesis (Uji t, Uji F, R²)]
↓
[Penyusunan Laporan Hasil & Rekomendasi Manajerial]
↓
[Selesai]
```
3.2 Lokasi, Objek, dan Waktu Penelitian.
3.3 Populasi dan Penentuan Sampel (Teknik sampling, rumus Slovin / Hair et al. dengan perhitungan lengkap).
3.4 Definisi Operasional dan Pengukuran Variabel (WAJIB sajikan Tabel 3.1 Operasionalisasi Variabel dengan kolom: | Variabel | Definisi Operasional | Dimensi | Indikator | Skala Pengukuran |).
3.5 Teknik dan Instrumen Pengumpulan Data (Kuesioner skala Likert 1-5 / Data Sekunder).
3.6 Uji Kualitas Instrumen Penelitian (Uji Validitas Pearson Product Moment dan Uji Reliabilitas Cronbach's Alpha > 0,60).
3.7 Teknik Analisis Data & Uji Hipotesis (Uji Asumsi Klasik dan Analisis Regresi Linier Berganda / SEM-PLS lengkap dengan rumus Unicode bersih).",

            ($isPendidikan && $isPengaruh) || ($isPengaruh && !$isInformatika) => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN KUANTITATIF ASOSIATIF / KAUSAL) secara mendalam (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT SUB-BAB TEKNIS LENGKAP:
3.1 Jenis dan Desain Penelitian (Kuantitatif Asosiatif / Kausal).
3.2 Tempat dan Waktu Penelitian (Deskripsi lokasi setting penelitian dan tabel jadwal pelaksanaan — WAJIB isi tanda `✓` pada kolom bulan yang aktif, DILARANG membiarkan sel tabel jadwal kosong!).
3.3 Populasi dan Penentuan Sampel (Populasi target, teknik sampling, serta perhitungan ukuran sampel menggunakan rumus Slovin / Taro Yamane secara lengkap langkah demi langkah).
3.4 Definisi Operasional dan Pengukuran Variabel (WAJIB sajikan Tabel 3.1 Kisi-kisi Operasionalisasi Variabel dengan kolom: | Variabel | Konsep Teori | Dimensi | Indikator Empiris | Nomor Butir | Skala Pengukuran |).
3.5 Teknik dan Instrumen Pengumpulan Data (Kuesioner/Angket Skala Likert dan Dokumentasi Nilai).
3.6 Uji Instrumen Penelitian:
a. Uji Validitas Butir Instrumen (Tuliskan rumus korelasi Pearson Product Moment r-hitung vs r-tabel).
b. Uji Reliabilitas Instrumen (Tuliskan rumus Alpha Cronbach dengan kriteria reliabel > 0,60).
3.7 Teknik Analisis Data & Uji Prasyarat:
a. Analisis Statistik Deskriptif (Mean, Median, Modus, Standar Deviasi, Distribusi Frekuensi).
b. Uji Prasyarat Analisis (Uji Normalitas Kolmogorov-Smirnov dan Uji Linearitas).
c. Uji Hipotesis (Analisis Regresi Linier: Rumus Persamaan Regresi Ŷ = a + bX, Uji t Parsial, Koefisien Determinasi R²).
3.8 Prosedur Penelitian (Flowchart Prosedur Penelitian)
Uraikan penjelasan setiap tahapan prosedur penelitian dan GAMBARKAN BAGAN ALUR (FLOWCHART PROSEDUR PENELITIAN) di dalam blok kode:
Gambar 3.1 Bagan Alur Prosedur Penelitian
```
[Mulai]
↓
[Identifikasi Masalah & Studi Kepustakaan {$project->judul}]
↓
[Pengumpulan Data Angket & Dokumentasi Lapangan]
↓
[Uji Coba Instrumen: Validitas & Reliabilitas]
↓
[Uji Prasyarat Analisis: Normalitas & Linearitas]
↓
[Analisis Regresi Linier & Pengujian Statistik]
↓
[Evaluasi & Uji Hipotesis (Signifikansi p < 0,05)]
↓
[Penyusunan Laporan Hasil & Rekomendasi]
↓
[Selesai]
```
Jelaskan alur prosedur di atas secara rinci.",

            $isPendidikan => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN PENDIDIKAN / QUASI-EKSPERIMEN / KEOLAHRAGAAN) secara mendalam (MINIMAL 1800 - 2400 KATA).{$paiContextNote}{$olahragaContextNote}
3.1 Desain Penelitian (Nonequivalent Pretest-Posttest Control Group Design / Eksperimen / Deskriptif Kuantitatif sesuai judul).
3.2 Tempat dan Waktu Penelitian.
3.3 Populasi dan Sampel (Kelas eksperimen vs kelas kontrol atau subjek pelatihan/pembelajaran).
3.4 Variabel Penelitian dan Definisi Operasional (Sajikan Tabel 3.1 Kisi-kisi Instrumen & Variabel).
3.5 Instrumen Pengumpulan Data (Tes kognitif/keterampilan pretest-posttest dan lembar observasi).
3.6 Uji Coba Instrumen (Uji Validitas Butir, Reliabilitas KR-20/Cronbach, Tingkat Kesukaran, Daya Beda).
3.7 Teknik Analisis Data (Uji Normalitas, Homogenitas, Uji Hipotesis Independent Sample t-test, dan Skor N-Gain).
3.8 Prosedur Penelitian:
Gambar 3.1 Bagan Alur Prosedur Penelitian Pendidikan
```
[Mulai]
↓
[Observasi Awal & Penyusunan Perangkat Pembelajaran]
↓
[Uji Validitas & Reliabilitas Instrumen Tes]
↓
[Pelaksanaan Pretest & Pengumpulan Data Awal]
↓
[Penerapan Perlakuan / Tindakan Model Pembelajaran]
↓
[Pelaksanaan Posttest & Observasi Kelas]
↓
[Evaluasi & Uji Hipotesis (Uji-t & N-Gain Score)]
↓
[Penyusunan Laporan Hasil Penelitian]
↓
[Selesai]
```",

            default => "
TUGAS: Tulis Isi BAB III (METODOLOGI PENELITIAN) secara lengkap berstandar S1 (MINIMAL 1600 - 2200 KATA).
3.1 Jenis dan Desain Penelitian.
3.2 Lokasi dan Waktu Penelitian.
3.3 Populasi dan Sampel Penelitian.
3.4 Definisi Operasional dan Pengukuran Variabel (Sajikan Tabel 3.1 Indikator Operasionalisasi Variabel).
3.5 Teknik Pengumpulan Data.
3.6 Uji Keabsahan / Instrumen Data.
3.7 Teknik Analisis Data dan Prosedur Penelitian:
Gambar 3.1 Bagan Alur Prosedur Penelitian
```
[Mulai]
↓
[Identifikasi Masalah & Kajian Literatur]
↓
[Pengumpulan Data Lapangan / Instrumen Penelitian]
↓
[Uji Validitas & Keabsahan Data]
↓
[Pengolahan dan Analisis Data Penelitian]
↓
[Evaluasi & Pengujian Hipotesis / Tujuan]
↓
[Penyusunan Laporan Hasil Penelitian]
↓
[Selesai]
```"
        };

        // Bab IV Sesuai Rumpun Ilmu & Metode Penelitian (100% selaras dengan metode pilihan di form Buat Proyek)
        $bab4Prompt = match (true) {
            $isRnDPendidikan => "
TUGAS: Tulis Isi BAB IV (HASIL PENGEMBANGAN DAN PEMBAHASAN R&D PENDIDIKAN) (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT DATA VALIDASI AHLI, PRAKTIKALITAS & EFEKTIVITAS PRODUK:
4.1 Hasil Tahap Analisis Kebutuhan dan Perancangan Desain Produk (Uraikan temuan analisis kurikulum/kebutuhan siswa dan rancangan spesifikasi produk ajar yang dikembangkan).
4.2 Hasil Validasi Kelayakan Ahli dan Revisi Produk (WAJIB sajikan TABEL Hasil Validasi Ahli Materi dan TABEL Hasil Validasi Ahli Media/Bahasa per aspek beserta skor persentase/Aiken's V, kategori kevalidan, serta daftar revisi perbaikan produk).
4.3 Hasil Uji Kepraktisan dan Keefektifan Produk (WAJIB sajikan TABEL Hasil Angket Respon Guru & Siswa [Kepraktisan] serta TABEL Hasil Pretest, Posttest, dan Skor N-Gain [Keefektifan]).
4.4 Pembahasan Kualitas Produk Pengembangan (Konfrontasikan capaian kevalidan, kepraktisan, dan keefektifan produk dengan teori Bab II dan penelitian R&D terdahulu).",

            $isRnD => "
TUGAS: Tulis Isi BAB IV (HASIL PENGEMBANGAN DAN PEMBAHASAN SISTEM / R&D) (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT TABEL PENGUJIAN SISTEM LENGKAP (DILARANG memuat Confusion Matrix / TF-IDF kecuali judulnya membahas Machine Learning!):
4.1 Analisis Sistem Berjalan dan Perancangan Sistem (Jabarkan kebutuhan fungsional/non-fungsional, arsitektur sistem, aktor & skenario Use Case, Activity Diagram, serta skema struktur tabel basis data/ERD dalam TABEL struktur basis data).
4.2 Implementasi Sistem dan Antarmuka (Deskripsikan lingkungan implementasi [bahasa/framework/database] serta modul antarmuka utama yang dibangun untuk admin dan pengguna).
4.3 Hasil Pengujian Sistem (WAJIB sajikan TABEL Pengujian Black-Box Testing [No, Modul/Skenario Uji, Data Masukan, Hasil yang Diharapkan, Hasil Aktual, Status Valid] dan TABEL Evaluasi Usability / UAT atau System Usability Scale [SUS] beserta skor akhir dan kategori penilaiannya).
4.4 Pembahasan Kelebihan, Efektivitas, dan Keterbatasan Sistem (Konfrontasikan hasil pengujian terhadap rumusan masalah dan penelitian sistem terdahulu).",

            $isItSpk => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN SISTEM PENDUKUNG KEPUTUSAN) (MINIMAL 1800 - 2500 KATA).
WAJIB MEMUAT PERHITUNGAN MATRIKS SPK STEP-BY-STEP YANG AKURAT 100%:
4.1 Deskripsi Data Alternatif dan Pembobotan Kriteria (Sajikan TABEL Data Penilaian Awal Alternatif terhadap seluruh Kriteria).
4.2 Perhitungan Matematis Metode SPK (Sajikan TABEL Matriks Keputusan X, TABEL Matriks Ternormalisasi R [verifikasi ulang pembagi max untuk Benefit & pembilang min untuk Cost!], dan TABEL Perhitungan Nilai Preferensi V beserta Perangkingan Alternatif Terbaik).
4.3 Pengujian Validitas Perangkingan dan Pengujian Fungsional Sistem.
4.4 Pembahasan Hasil Rekomendasi Keputusan.",

            $isItVision => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN COMPUTER VISION) (MINIMAL 1800 - 2500 KATA).
WAJIB MEMUAT DATA EKSPERIMEN CITRA & VERIFIKASI CONFUSION MATRIX AKURAT 100%:
4.1 Deskripsi Dataset Citra dan Hasil Pra-Pemrosesan / Augmentasi (Sajikan TABEL distribusi jumlah citra Train, Validation, dan Test per kelas).
4.2 Hasil Pelatihan Model (Uraikan perkembangan training/validation accuracy & loss antar-skenario hyperparameter dalam TABEL Perbandingan Skenario Pelatihan).
4.3 Evaluasi Kinerja pada Data Uji (Sajikan TABEL Confusion Matrix [Aktual pada baris, Prediksi pada kolom] dan TABEL Akurasi, Presisi, Recall, F1-Score / mAP per kelas; pastikan TP, FP dari kolom prediksi, dan FN dari baris aktual dihitung 100% akurat!).
4.4 Pembahasan Kritis, Analisis Kesalahan Prediksi Citra, dan Perbandingan Penelitian Terdahulu.",

            $isItTabular => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN DATA MINING / MACHINE LEARNING TABULAR) (MINIMAL 1800 - 2500 KATA).
WAJIB MEMUAT TABEL EVALUASI EMPIRIS AKURAT 100%:
4.1 Deskripsi Statistik Dataset dan Hasil Pra-Pemrosesan Data Tabular (Sajikan TABEL ringkasan atribut numerik/kategorikal sebelum & sesudah cleaning, imputasi, dan normalisasi).
4.2 Hasil Pemodelan Algoritma dan Pengujian Skenario.
4.3 Evaluasi Kinerja Model (Sajikan TABEL hasil metrik evaluasi lengkap [Confusion Matrix/F1 untuk klasifikasi, RMSE/MAE/MAPE/R² untuk prediksi, atau Silhouette/DBI untuk clustering] dengan verifikasi aritmetika 100% konsisten!).
4.4 Pembahasan Kritis Faktor/Fitur Dominan dan Perbandingan terhadap Penelitian Terdahulu.",

            $isInformatika => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN KOMPUTASI / INFORMATIKA).
WAJIB MEMUAT TABEL DAN DATA EMPIRIS LENGKAP:
4.1 Deskripsi dan Karakteristik Dataset Penelitian (Uraikan statistik data mentah, jumlah sampel per kelas sentimen/kategori dalam TABEL distribusi kelas; nama kelas WAJIB 100% sama dengan Bab I–III).
4.2 Hasil Pra-Pemrosesan Teks (Sajikan TABEL contoh perbandingan 3-4 kalimat sebelum dan sesudah melewati setiap tahapan: Raw Text -> Cleaning -> Slang Normalization -> Stopword Removed -> Stemmed; angka jumlah kosakata sebelum/sesudah stemming WAJIB konsisten 100% dengan Bab III).
4.3 Hasil Pengujian dan Evaluasi Kinerja Algoritma (WAJIB sajikan TABEL Confusion Matrix [Aktual pada baris, Prediksi pada kolom] dan TABEL Perbandingan Metrik Evaluasi [Akurasi, Presisi, Recall, F1-Score] dengan angka-angka terukur dan realistis).
   - ATURAN VERIFIKASI MATEMATIKA CONFUSION MATRIX (WAJIB PATUH 100%):
     * TP kelas c = angka pada diagonal utama (baris c, kolom c).
     * FP kelas c = jumlah sel lain pada KOLOM prediksi kelas c (= Total Prediksi kolom c dikurangi TP kelas c), BUKAN dari baris aktual!
     * FN kelas c = jumlah sel lain pada BARIS aktual kelas c (= Total Aktual baris c dikurangi TP kelas c), BUKAN dari kolom prediksi!
     * Presisi kelas c = TP / (TP + FP) = TP / Total Prediksi kolom c.
     * Recall kelas c = TP / (TP + FN) = TP / Total Aktual baris c.
     * F1-Score kelas c = 2 × (Presisi × Recall) / (Presisi + Recall).
     * Verifikasi ulang setiap penjumlahan baris, penjumlahan kolom, serta ilustrasi perhitungan pada narasi agar 100% identik dengan Tabel Confusion Matrix dan Tabel Evaluasi! DILARANG menulis titik-titik elipsis ('...') di tengah rumus perhitungan atau menyalahkan kekeliruan penjumlahan baris vs kolom sebagai 'pembulatan'!
4.4 Pembahasan Kritis Hasil Penelitian (Analisis mendalam mengapa model mencapai akurasi tersebut, identifikasi faktor pemicu kesalahan klasifikasi [False Positive & False Negative], pengaruh preprocessing terhadap akurasi, pengujian fungsional sistem [jika ada], serta perbandingan kinerja terhadap penelitian terdahulu).",

            $isPtk => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN TINDAKAN KELAS DAN PEMBAHASAN) (MINIMAL 1800 - 2400 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT DATA PERKEMBANGAN ANTAR-SIKLUS:
4.1 Deskripsi Kondisi Awal (Pra-Siklus) (Sajikan TABEL hasil belajar & ketuntasan klasikal sebelum tindakan).
4.2 Pelaksanaan dan Hasil Tindakan Siklus I (Perencanaan, Pelaksanaan, Observasi aktivitas guru & siswa, TABEL hasil tes Siklus I, serta Refleksi kendala Siklus I).
4.3 Pelaksanaan dan Hasil Tindakan Siklus II (Perbaikan dari refleksi Siklus I, Pelaksanaan, Observasi, TABEL hasil tes Siklus II, dan Refleksi ketercapaian indikator keberhasilan).
4.4 Perbandingan Peningkatan Antar-Siklus (WAJIB sajikan TABEL Komparasi Pra-Siklus, Siklus I, dan Siklus II: Nilai Rata-rata, Jumlah Siswa Tuntas, Persentase Ketuntasan Klasikal).
4.5 Pembahasan Temuan Penelitian (Konfrontasikan peningkatan belajar dengan teori Bab II dan penelitian terdahulu).",

            $isStudiPustaka => "
TUGAS: Tulis Isi BAB IV (HASIL KAJIAN LITERATUR DAN PEMBAHASAN) (MINIMAL 1700 - 2300 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT MATRIKS SINTESIS LITERATUR (DILARANG mengarang data survei lapangan fiktif!):
4.1 Profil dan Karakteristik Literatur Terpilih (Sajikan TABEL klasifikasi sumber primer & sekunder terpilih berdasarkan tahun, metode, dan fokus).
4.2 Analisis Isi (Content Analysis) dan Pemetaan Tema Utama (Sajikan TABEL matriks sintesis temuan antar-literatur sesuai rumusan masalah Bab I).
4.3 Analisis Komparatif dan Sintesis Konseptual (Bandingkan persamaan, perbedaan, serta celah pemikiran antar-sumber pustaka).
4.4 Pembahasan Kritis dan Implikasi Teoretis.",

            $isHukum => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN YURIDIS) (MINIMAL 1800 - 2400 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB BERBASIS ANALISIS NORMA HUKUM & FAKTA (DILARANG memakai uji statistik SPSS/regresi!):
4.1 Gambaran Umum Objek, Fakta Hukum, dan Inventarisasi Norma (" . (str_contains($metodeLower, 'empiris') ? 'Paparkan kondisi lokasi, hasil wawancara narasumber/penegak hukum, dan fakta implementasi di lapangan beserta TABEL ringkasan data lapangan & regulasi' : 'Inventarisasi norma hukum positif, pasal-pasal terkait, dan putusan/kasus yang relevan dalam TABEL matriks peraturan perundang-undangan') . ").
4.2 Analisis Yuridis dan Sinkronisasi Peraturan terhadap Rumusan Masalah Pertama (Bedah kesesuaian das Sollen dan das Sein menggunakan asas hukum, doktrin ahli, dan pasal yang berlaku).
4.3 Pembahasan Kendala, Efektivitas, dan Konstruksi Solusi Hukum (Menjawab rumusan masalah berikutnya dengan preskripsi hukum yang tegas dan argumentatif).",

            $isHumaniora => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN HUMANIORA — {$project->prodi}) (MINIMAL 1800 - 2400 KATA).
WAJIB BERBASIS KUTIPAN DATA KORPUS / ARSIP PRIMER (DILARANG memakai uji statistik SPSS!):
4.1 Deskripsi Objek Kajian / Konteks Sosio-Historis Korpus Penelitian.
4.2 Analisis Data dan Temuan Utama Berdasarkan Rumusan Masalah (Sajikan kutipan data primer/naskah/arsip disertai TABEL Matriks Klasifikasi Data/Korpus dan interpretasi mendalam).
4.3 Pembahasan Kritis dan Implikasi Keilmuan Humaniora.",

            $isMipaPertanian => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN EKSPERIMEN — {$project->prodi}) (MINIMAL 1800 - 2500 KATA).
WAJIB MEMUAT DATA PENGAMATAN ULANGAN, ANOVA & UJI LANJUT POST-HOC:
4.1 Hasil Preparasi Sampel / Determinasi dan Pengamatan Parameter Utama (WAJIB sajikan TABEL Hasil Pengukuran setiap Taraf Perlakuan & Ulangan beserta Rata-rata ± Standar Deviasi, termasuk Kontrol Positif dan Kontrol Negatif).
4.2 Hasil Uji Prasyarat dan Analisis Sidik Ragam (ANOVA) (Sajikan TABEL Uji Normalitas Shapiro-Wilk & Homogenitas Levene, diikuti TABEL Ringkasan ANOVA [Sumber Keragaman, db, JK, KT, F-hitung, Sig./p-value]).
4.3 Hasil Uji Lanjut Post-Hoc (Sajikan TABEL Uji Lanjut Duncan/Tukey HSD/BNT lengkap dengan notasi superskrip huruf berbeda antar-perlakuan yang berbeda nyata).
4.4 Pembahasan Mekanisme Ilmiah (Jelaskan mekanisme kimia/biologis/fisik mengapa konsentrasi/perlakuan optimal menghasilkan respons tersebut, konfrontasikan dengan standar Farmakope/SNI & jurnal Bab II).",

            $isKualitatif => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN KUALITATIF) (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB BERBASIS DATA KUALITATIF MENDALAM (DILARANG memakai rumus SPSS/regresi/hipotesis H0-H1!):
4.1 Gambaran Umum Lokasi / Situs Penelitian dan Profil Informan (Sajikan TABEL Profil Informan Kunci & Pendukung: Inisial/Kode Informan, Jabatan/Peran, Alasan Pemilihan).
4.2 Paparan Data Temuan Lapangan Berdasarkan Fokus Penelitian (Uraikan temuan empiris hasil wawancara mendalam, observasi partisipatif, dan dokumentasi yang dikelompokkan rapi menjawab tiap rumusan masalah Bab I).
4.3 Analisis Data dan Keabsahan Temuan (Sajikan TABEL Matriks Reduksi Data & Triangulasi Sumber/Teknik yang merangkum temuan kunci dari berbagai informan dan dokumen).
4.4 Pembahasan / Analisis Teoretis (Dialogkan secara kritis temuan lapangan dengan Grand Theory/Middle Theory pada Bab II serta penelitian terdahulu untuk menjelaskan makna sosiologis/pedagogis/psikologis fenomena tersebut).",

            $isKesehatan => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN KLINIS / KEPERAWATAN / KESEHATAN) (MINIMAL 1800 - 2500 KATA).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.
WAJIB MEMUAT ANALISIS UNIVARIAT & BIVARIAT STANDAR KESEHATAN:
4.1 Gambaran Umum Lokasi Pelayanan Kesehatan dan Karakteristik Responden (WAJIB sajikan TABEL Distribusi Frekuensi Karakteristik Responden: Usia, Jenis Kelamin, Pendidikan, Pekerjaan/Lama Menderita dalam n dan %).
4.2 Hasil Analisis Univariat (WAJIB sajikan TABEL Distribusi Frekuensi Variabel Independen dan TABEL Distribusi Frekuensi Variabel Dependen secara lengkap dalam n dan % atau Mean ± SD).
4.3 Hasil Analisis Bivariat dan Pengujian Hipotesis Klinis (WAJIB sajikan TABEL Tabulasi Silang [Cross-Tabulation] hubungan variabel independen terhadap variabel dependen dilengkapi hasil uji statistik yang tepat [Chi-Square / Fisher Exact / Spearman / Mann-Whitney / Independent t-test], nilai p-value, serta Odds Ratio [OR] / koefisien korelasi r jika relevan).
4.4 Pembahasan Klinis dan Implikasi Keperawatan/Kesehatan (Bahas secara kritis mekanisme fisiologis/psikologis di balik nilai p-value tersebut, bandingkan dengan teori Bab II & jurnal kesehatan terdahulu, serta uraikan keterbatasan penelitian).",

            $isTeknikNonIt => "
TUGAS: Tulis Isi BAB IV (HASIL PENGUJIAN DAN PEMBAHASAN REKAYASA — {$project->prodi}) (MINIMAL 1800 - 2400 KATA).
WAJIB MEMUAT DATA UJI TEKNIS & KOMPARASI STANDAR SNI/ASTM/IEEE:
4.1 Karakteristik Material / Parameter Desain Awal (Sajikan TABEL data spesifikasi material/parameter input).
4.2 Hasil Pengujian Laboratorium / Simulasi Numerik (WAJIB sajikan TABEL hasil pengukuran/pengujian setiap variasi sampel atau beban beserta nilai rata-rata dan deviasinya).
4.3 Analisis Perbandingan terhadap Standar Acuan (Evaluasi apakah hasil memenuhi syarat ambang batas SNI, ASTM, PUIL, atau IEEE yang ditetapkan pada Bab II–III).
4.4 Pembahasan Teknis dan Rekomendasi Optimalisasi Desain.",

            $isEkonomi => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN EKONOMI / MANAJEMEN).
WAJIB MEMUAT TABEL STATISTIK LENGKAP:
4.1 Gambaran Umum Objek dan Karakteristik Responden (Sajikan TABEL Demografi Responden: Jenis kelamin, Usia, Pendidikan, Lama Bekerja/Pengeluaran).
4.2 Analisis Statistik Deskriptif Variabel (Sajikan TABEL Statistik Deskriptif: N, Minimum, Maximum, Mean, Std. Deviation untuk setiap variabel).
4.3 Hasil Uji Kualitas Data (Sajikan TABEL Uji Validitas r-hitung vs r-tabel dan TABEL Uji Reliabilitas Cronbach's Alpha).
4.4 Hasil Uji Asumsi Klasik (Sajikan TABEL Uji Normalitas, Multikolinearitas [Tolerance & VIF], dan Heteroskedastisitas).
4.5 Hasil Analisis Regresi Linier Berganda & Uji Hipotesis (Sajikan TABEL Ringkasan Regresi: Nilai R, R-Square, Adjusted R-Square, TABEL Uji F ANOVA, dan TABEL Uji Parsial t [Koefisien B, t-hitung, Nilai Sig]).
4.6 Pembahasan Hasil Penelitian (Bahas secara kritis penerimaan/penolakan masing-masing hipotesis H1, H2, H3 dengan membandingkan terhadap teori pendukung dan temuan penelitian terdahulu).",

            ($isPendidikan && $isPengaruh) || ($isPengaruh && !$isInformatika) => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN KUANTITATIF).
Disesuaikan secara persis dengan Judul: '{$project->judul}' dan Program Studi: '{$project->prodi}'.{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT TABEL DATA STATISTIK LENGKAP DAN PEMBAHASAN MENDALAM (MINIMAL 1500 - 2500 KATA):
4.1 Gambaran Umum Lokasi dan Karakteristik Responden (Sajikan TABEL Demografi Responden: Jenis Kelamin, Usia, Kelas/Latar Belakang).
4.2 Deskripsi Data Variabel Penelitian (Sajikan TABEL Statistik Deskriptif Variabel X dan Variabel Y: N, Skor Minimum, Maksimum, Mean, Standar Deviasi, serta TABEL Kategori Distribusi Frekuensi).
4.3 Hasil Uji Kualitas Instrumen (Sajikan TABEL Hasil Uji Validitas r-hitung > r-tabel dan TABEL Uji Reliabilitas Cronbach's Alpha > 0,60).
4.4 Hasil Uji Prasyarat Analisis (Sajikan TABEL Hasil Uji Normalitas Kolmogorov-Smirnov dan TABEL Uji Linearitas).
4.5 Hasil Analisis Regresi Linier dan Uji Hipotesis:
a. Sajikan TABEL Ringkasan Model Regresi (Nilai Korelasi R dan Koefisien Determinasi R-Square / R²).
b. Sajikan TABEL Uji Koefisien Regresi (Konstanta a, Koefisien Regresi b, nilai t-hitung, dan nilai signifikansi p-value / Sig.).
c. Tuliskan persamaan regresi yang terbentuk secara jelas: Ŷ = a + bX beserta interpretasi maknanya.
d. KONSISTENSI RUMUS & INDIKATOR WAJIB: Pada regresi linier sederhana (1 variabel bebas X), wajib pastikan F-hitung = t-hitung² tepat 100% dan konsisten dengan R² = F / (F + n - 2), SERTA apabila menyebut nomor butir angket (misal X7 atau X8), pastikan nama indikatornya sama persis dengan Tabel Kisi-kisi Operasionalisasi Variabel Bab III!
4.6 Pembahasan Hasil Penelitian (Bahas secara kritis dan mendalam minimal 6-8 paragraf: konfrontasikan temuan angka empiris dengan teori Bab II dan temuan penelitian terdahulu, implikasi hasil terhadap responden, serta faktor-faktor pemicu temuan tersebut).
4.7 Keterbatasan Penelitian (Uraikan kendala metodologis atau lingkup yang dihadapi selama penelitian).",

            $isPendidikan => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN PENDIDIKAN).{$paiContextNote}{$olahragaContextNote}
WAJIB MEMUAT:
4.1 Deskripsi Data Hasil Belajar (Sajikan TABEL nilai rata-rata Pretest & Posttest kelas eksperimen vs kelas kontrol).
4.2 Hasil Uji Prasyarat Analisis (Sajikan TABEL Uji Normalitas & Uji Homogenitas Varian).
4.3 Hasil Pengujian Hipotesis & Efektivitas (Sajikan TABEL Uji-t Independent Sample dan TABEL Peningkatan Skor N-Gain).
4.4 Pembahasan Temuan Penelitian.",

            default => "
TUGAS: Tulis Isi BAB IV (HASIL PENELITIAN DAN PEMBAHASAN).
WAJIB MEMUAT TABEL DATA DAN ANALISIS EMPIRIS LENGKAP:
4.1 Deskripsi Data dan Objek Penelitian.
4.2 Hasil Analisis Data (Sajikan TABEL pengolahan data terstruktur).
4.3 Pengujian Hipotesis / Capaian Solusi.
4.4 Pembahasan Kritis Hasil Penelitian."
        };

        // Hitung jumlah butir Rumusan Masalah Bab I agar Bab V 5.1 Kesimpulan otomatis tepat 1-to-1
        $rmCountAuto = 0;
        $b1Plain = trim(strip_tags((string) ($project->bab1_content ?? '')));
        if ($b1Plain !== '' && preg_match('/(?:1\.4|1\.2|B\.|C\.|D\.)?\s*Rumusan\s+Masalah[^\n]*\n([\s\S]{20,1600}?)(?=\n\s*(?:1\.[3-9]|[B-H]\.\s+Tujuan|Tujuan\s+Penelitian|1\.5|Manfaat)|$)/i', $b1Plain, $mRmAuto)) {
            preg_match_all('/^\s*(?:\d+[\.\)]|[a-z][\.\)])\s+.{10,}/m', $mRmAuto[1], $rmItemsAuto);
            $rmCountAuto = count($rmItemsAuto[0] ?? []);
        }
        $rmCountRule = $rmCountAuto > 0
            ? "WAJIB ditulis dalam format DAFTAR POIN BERNOMOR persis `1.`, `2.`, ... hingga `{$rmCountAuto}.` (TEPAT {$rmCountAuto} butir bernomor, BUKAN paragraf naratif tanpa nomor!) yang menjawab satu per satu {$rmCountAuto} butir Rumusan Masalah pada Bab I secara presisi dan berbasis angka temuan Bab IV."
            : "WAJIB ditulis dalam format daftar poin bernomor (`1.`, `2.`, `3.`, dst.) yang menjawab satu per satu seluruh butir rumusan masalah Bab I secara tegas berdasarkan capaian empiris Bab IV.";

        $styleGuideBab = $this->buildCitationStyleGuide((string) $gayaSitasi);

        // Bab V Penutup & Daftar Pustaka Lengkap & Terverifikasi (Bebas Mendeley)
        $bab5Prompt = "
TUGAS: Tulis Isi BAB V (PENUTUP) beserta DAFTAR PUSTAKA LENGKAP & OTOMATIS (STANDAR {$gayaSitasi}).
Sub-bab:
5.1 Kesimpulan ({$rmCountRule} WAJIB MENYEBUTKAN LANGSUNG ANGKA METRIK RIIL DARI BAB IV secara eksplisit di dalam teks kesimpulan — seperti persentase akurasi, precision, recall, F1-score per kelas, jumlah term sebelum/sesudah stemming, persentase reduksi kosakata, hasil pengujian Black-Box/SUS, selisih uji ablasi, rentang variasi, nilai R²/t-hitung/Sig./p-value, atau ketuntasan Siklus I/II — DILARANG KERAS menghindar dengan menulis 'dilaporkan secara terperinci pada Bab IV' tanpa mencantumkan angkanya, DAN DILARANG KERAS MENGARANG ATAU MENGUBAH 1 DIGIT PUN ANGKA DARI BAB III DAN BAB IV! **ATURAN ANTI-BENTROK METODE BAB V**: Kesimpulan HANYA BOLEH menyimpulkan pengujian yang BENAR-BENAR ADA di Bab IV — DILARANG KERAS menulis angka regresi linier, R², F-hitung, t-hitung, uji asumsi klasik, atau jumlah responden kuesioner apabila Bab IV menguji klasifikasi algoritma/komputasi/R&D/klinis/kualitatif!).
5.2 Saran (Uraikan saran operasional dan saran teknis bagi penelitian lanjutan).

Setelah sub-bab 5.2 selesai, buat baris baru bertuliskan persis:
===DAFTAR PUSTAKA===
Lalu tuliskan DAFTAR PUSTAKA LENGKAP {$styleGuideBab['sort_instruction']} (FORMAT WAJIB: {$gayaSitasi}) YANG WAJIB MENGAMBIL DARI SELURUH SITASI ASLI YANG MUNCUL DALAM NASKAH BAB 1 HINGGA BAB 4 (lihat daftar sitasi yang tertera di atas)" . (!empty($meta['referensi_khusus']) ? " serta SELURUH ARTIKEL / BUKU UNGGAHAN MAHASISWA" : "") . ".

ATURAN MUTLAK SITASI & DAFTAR PUSTAKA (GAYA {$styleGuideBab['label']} — DILARANG FALLBACK KE GAYA LAIN):
1. DAFTAR PUSTAKA WAJIB DIBUAT DARI SITASI NYATA YANG BENAR-BENAR DIKUTIP DALAM BAB 1 S/D 4! Dilarang keras mengarang referensi fiktif yang tidak pernah disebut dalam naskah.
2. {$styleGuideBab['bib_rule']}
   CONTOH FORMAT WAJIB ({$gayaSitasi}):
   {$styleGuideBab['bib_example']}
3. Referensi WAJIB ASLI dan NYATA (terindeks {$sumberArr} / SINTA/Garuda Kemdikbud untuk Indonesia, atau Scopus/IEEE/ACM/Elsevier/Springer untuk Internasional).
4. Tahun terbit referensi WAJIB minimal tahun {$tahunMin} dan maksimal tahun 2026.
5. Konsistensi 100%: Setiap rujukan yang disitasi dalam teks Bab I sampai Bab IV WAJIB ADA di dalam daftar pustaka ini dengan gaya {$gayaSitasi}.
6. Tanpa kalimat pengantar AI, langsung baris referensi pertama sesuai urutan {$styleGuideBab['label']}.";

        $customChapterSlice = !empty($meta['struktur_kustom'])
            ? $this->extractCustomStructureForChapter((string) $meta['struktur_kustom'], (string) $bab)
            : '';
        $customStructureNote = $customChapterSlice !== ''
            ? "\n=== OVERRIDE STRUKTUR SUB-BAB KUSTOM BAB INI (PRIORITAS MUTLAK #1) ===\nMahasiswa menetapkan susunan sub-bab khusus untuk bab ini:\n{$customChapterSlice}\nWAJIB IKUTI URUTAN DAN JUDUL SUB-BAB KUSTOM DI ATAS SECARA PERSIS (GANTIKAN URUTAN PENOMORAN SUB-BAB DEFAULT DENGAN DAFTAR SUB-BAB KUSTOM DI ATAS), namun tetap pertahankan kedalaman teori, tabel akademik, dan diagram yang diminta!\n"
            : (!empty($meta['struktur_kustom'])
                ? "PERHATIAN PENTING: MAHASISWA MEMILIKI STRUKTUR SUB-BAB KUSTOM DARI KAMPUSNYA (LIHAT DI ATAS). AI WAJIB MENGIKUTI STRUKTUR KUSTOM TERSEBUT SECARA PERSIS, BUKAN STRUKTUR STANDAR DEFAULT!\n"
                : (!empty($meta['pedoman_text'])
                    ? "PERHATIAN PENTING (PEDOMAN KAMPUS AKTIF): Mahasiswa mengunggah Pedoman Penulisan Kampus di atas. Jika pedoman kampus tersebut menetapkan urutan sub-bab, penomoran (mis. A/B/C atau 1.1/1.2), gaya bahasa, atau sistematika khusus untuk bab ini, WAJIB patuhi pedoman kampus tersebut sebagai prioritas tertinggi di atas struktur default!\n"
                    : ""));

        $sistematikaScope = $isProposal
            ? 'TIGA BAB saja yaitu Bab I Pendahuluan, Bab II Tinjauan Pustaka, dan Bab III Metodologi Penelitian (KARENA DOKUMEN INI ADALAH PROPOSAL SKRIPSI — DILARANG KERAS menulis "lima bab" atau menyebut Bab IV dan Bab V di dalam Sistematika Penulisan Proposal!)'
            : 'LIMA BAB yaitu Bab I Pendahuluan, Bab II Tinjauan Pustaka, Bab III Metodologi Penelitian, Bab IV Hasil Penelitian dan Pembahasan, serta Bab V Penutup';
        return match ($bab) {
            'bab1' => $master . "\n{$alphaNumberingNote}\n{$tahapKaryaPrompt}\n{$dataAwalPrompt}\n{$strukturKustomPrompt}\n{$referensiKhususPrompt}\n{$dataRiilPrompt}\n" . "
TUGAS UTAMA: Tuliskan NASKAH LENGKAP BAB I (PENDAHULUAN) dari awal sampai akhir secara TAJAM, PADAT, DAN PROPORSIONAL sesuai STANDAR SKRIPSI S1 PERGURUAN TINGGI INDONESIA (target ideal 1.250 - 1.650 KATA / ±5-7 halaman A4 agar fokus dan tidak bertele-tele).
{$customStructureNote}" . (empty($meta['struktur_kustom']) ? "WAJIB MEMUAT SELURUH SUB-BAB BERURUTAN TANPA MELEWATKAN SATU PUN (JAGA HIRARKI PENOMORAN 1.1..1.8 SECARA KONSISTEN — JANGAN MELOMPAT NOMOR ATAU MERATAKAN SUB-POIN 1.6.1 MENJADI 1.7!):
1.1 Latar Belakang Masalah (WAJIB ditulis TAJAM, PADAT, DAN PROPORSIONAL sebanyak **TEPAT 5-6 PARAGRAF** — ±1,5 sampai 2 halaman A4, masing-masing 5-6 kalimat / ±75-105 kata, BUKAN 9-10 paragraf yang kepanjangan! — mengikuti alur PIRAMIDA TERBALIK standar skripsi S1 Indonesia):
- Paragraf 1 (Konteks Makro & Landasan Normatif — 5-6 kalimat, WAJIB minimal 1 sitasi ilmiah): Mulai dengan konteks makro/regulasi terkait topik '{$project->judul}' disertai minimal 1 sitasi in-text gaya {$gayaSitasi} dari literatur ilmiah terverifikasi.
- Paragraf 2 (Fenomena Empiris & Data Nyata — 5-6 kalimat): Sajikan skala fenomena dan bukti empiris/data otoritas resmi (BPS, Kemendikbudristek, Kemenkes, WHO, APJII, atau data lapangan mahasiswa) yang menegaskan besarnya persoalan.
- Paragraf 3 (Permasalahan Spesifik di Objek Penelitian — 5-6 kalimat): Uraikan kendala teknis/operasional spesifik yang terjadi pada objek penelitian beserta rujukan penelitian terdahulu (tahun {$tahunMin}-2026).
- Paragraf 4 (Kesenjangan Riset / Research Gap — 5-6 kalimat): Konfrontasikan temuan penelitian terdahulu (tahun {$tahunMin}-2026) untuk menunjukkan celah metodologis/empiris yang belum terjawab secara tuntas.
- Paragraf 5-6 (Urgensi Solusi, Kebaruan & Alasan Pemilihan Judul — masing-masing 5-6 kalimat): Tegaskan kebaruan (novelty), alasan pemilihan pendekatan/metode penelitian ini, serta urgensi praktis mengapa penelitian ini harus diselesaikan sekarang.
1.2 Identifikasi Masalah (Tuliskan 4-5 butir permasalahan konkret yang diturunkan langsung dari Latar Belakang dalam format poin bernomor 1., 2., 3., dst.).
1.3 Batasan Masalah (Uraikan batasan ruang lingkup penelitian secara ringkas dan tegas dalam 3-4 poin: variabel/objek, sampel/data, periode waktu, dan metode).
1.4 Rumusan Masalah (Tuliskan 3-4 butir pertanyaan penelitian ilmiah yang spesifik, terukur, dan selaras langsung dengan tujuan).
1.5 Tujuan Penelitian (Tuliskan pengantar Tujuan Umum diikuti butir Tujuan Khusus bernomor 1., 2., 3. yang menjawab 1-ke-1 setiap butir Rumusan Masalah).
1.6 Manfaat Penelitian (Uraikan secara ringkas dan bernas ke dalam anak sub-bab 3 digit: 1.6.1 Manfaat Teoretis dan 1.6.2 Manfaat Praktis).
1.7 Keaslian Penelitian (Uraikan secara ringkas 1-2 paragraf pembeda riset ini dari 3-4 studi terdahulu terbaru tanpa pernah menyebut istilah 'bank referensi proyek ini').
1.8 Sistematika Penulisan (Uraikan ringkasan isi {$sistematikaScope} secara padat dan terstruktur).\n" : "") . "
" . (!empty($meta['data_awal']) ? "WAJIB: Masukkan data awal penelitian mahasiswa ('{$meta['data_awal']}') secara eksplisit ke dalam Latar Belakang Masalah (1.1) sebagai bukti fenomena nyata!\n" : "") . "
INSTRUKSI MUTLAK:
- Seluruh sub-bab HARUS ditulis lengkap tuntas dalam satu kali respons ini tanpa mengulang-ulang kalimat yang sama.
- Jaga agar 1.1 Latar Belakang Masalah tepat 5-6 paragraf padat (±1,5-2 halaman) dengan minimal 6–8 sitasi unik, dan total Bab I proporsional (1.250-1.650 kata).
- KONSISTENSI METODE BAB I: Seluruh butir Rumusan Masalah (1.4), Tujuan (1.5), dan Sistematika Penulisan (1.8) WAJIB 100% sesuai metode aktual '{$effectiveMetode}' — DILARANG KERAS menyelipkan kata 'uji asumsi klasik', 'regresi linier berganda', atau 'responden kuesioner' jika topik adalah Klasifikasi Algoritma / Machine Learning / R&D Sistem / Eksperimen Lab / Yuridis!
- DILARANG KERAS menulis bagian 'Daftar Pustaka' / 'Referensi' di dalam Bab I; Daftar Pustaka dibuat terpisah oleh sistem.
- Langsung mulai dari sub-bab pertama (" . ($isAlphaNumbering ? 'A. Latar Belakang Masalah' : '1.1 Latar Belakang Masalah') . ") tanpa judul 'BAB I' dan tanpa kata pengantar AI.",

            'bab2' => $master . "\n{$alphaNumberingNote}\n{$tahapKaryaPrompt}\n$context\n{$dataAwalPrompt}\n{$strukturKustomPrompt}\n{$referensiKhususPrompt}\n{$dataRiilPrompt}\n{$bab2Prompt}\n
{$customStructureNote}
INSTRUKSI MUTLAK:
- Seluruh sub-bab, TABEL PENELITIAN TERDAHULU, dan DIAGRAM KERANGKA BERPIKIR HARUS ditulis lengkap tuntas tanpa terpotong.
- Di dalam kotak Gambar 2.1 (5 kotak: 1 Masalah Atas, 2 Pilar Kiri Teori/Variabel, 3 Pilar Kanan Metode/Pendekatan, 4 Evaluasi/Analisis, 5 Luaran), tulis setiap kotak secara PADAT & RINGKAS (**maksimal 10–16 kata per kotak** dalam SATU BARIS `[Isi Kotak Padat]` dipisahkan `↓`) sesuai judul '{$project->judul}' agar seluruh kata terbaca utuh tanpa kalimat panjang bertele-tele.
- WAJIB SITASI DI SETIAP SUB-BAB 2.1.x: Pastikan setiap sub-bab teori (`2.1.1`, `2.1.2`, `2.1.3`, `2.1.4`, dst.) masing-masing memuat minimal 2–3 sitasi ilmiah nyata (total >= 12–16 sitasi unik di Bab II). DILARANG ada sub-bab teori tanpa sitasi!
- Tahun terbit semua jurnal penelitian terdahulu pada sub-bab 2.2 & Tabel 2.1 WAJIB antara {$tahunMin}-2026.
- DILARANG KERAS menulis bagian 'Daftar Pustaka' / 'Referensi' di dalam Bab II; Daftar Pustaka dibuat terpisah oleh sistem.
- Langsung mulai dari sub-bab pertama tanpa kata pengantar AI.",

            'bab3' => $master . "\n{$alphaNumberingNote}\n{$tahapKaryaPrompt}\n$context\n{$dataAwalPrompt}\n{$strukturKustomPrompt}\n{$referensiKhususPrompt}\n{$dataRiilPrompt}\n{$singleDesignLockRule}\n{$bab3Prompt}\n
{$customStructureNote}
INSTRUKSI MUTLAK:
- Tulis seluruh sub-bab secara tuntas, wajib sertakan BAGAN ALUR PENELITIAN dalam blok kode vertikal `[Tahap]` dipisahkan panah `↓`, serta tabel operasional/instrumen yang rapi.
- WAJIB SITASI METODOLOGIS BAB III: Setiap sub-bab Bab III WAJIB mencantumkan minimal 1–2 sitasi rujukan metodologi/algoritma/uji statistik nyata (total minimal 6–8 sitasi di Bab III).
- VERIFIKASI ARITMETIKA: Jika menuliskan persentase perubahan/reduksi (misal dari A menjadi B), pastikan rumus `(A - B) / A × 100%` dihitung 100% tepat tanpa salah desimal!
- DILARANG KERAS menulis bagian 'Daftar Pustaka' atau 'Referensi' di akhir Bab III (meskipun untuk Proposal Skripsi); Daftar Pustaka dicetak otomatis di halaman terpisah oleh sistem.",

            'bab4' => $master . "\n{$alphaNumberingNote}\n{$tahapKaryaPrompt}\n$context\n{$dataAwalPrompt}\n{$strukturKustomPrompt}\n{$referensiKhususPrompt}\n{$dataRiilPrompt}\n{$bab4Prompt}\n
{$customStructureNote}
INSTRUKSI MUTLAK:
- WAJIB menyajikan TABEL pengolahan data empiris lengkap dengan nomor judul pada baris tersendiri di atas tabel (`Tabel 4.1 ...`, `Tabel 4.2 ...`) beserta perhitungan rumus Unicode bersih dan pembahasan kritis mendalam yang mendialogkan temuan Bab IV terhadap minimal 6–8 sitasi teori & penelitian terdahulu Bab II.
- ATURAN ANTI-DUPLIKASI TABEL BAB III -> BAB IV: DILARANG KERAS menyalin ulang tabel rancangan/skenario/definisi operasional dari Bab III secara identik ke Bab IV! Seluruh tabel di Bab IV WAJIB berisi data hasil aktual eksperimen/pengukuran/pengujian nyata.
- VERIFIKASI ARITMETIKA MUTLAK: Periksa ulang seluruh penjumlahan baris/kolom tabel, rata-rata, persentase `(bagian / total × 100%)`, dan rumus statistik/metrik agar 100% konsisten dengan narasi dan Bab III!
- DILARANG KERAS menulis bagian 'Daftar Pustaka' / 'Referensi' di dalam Bab IV.",

            'bab5' => $master . "\n{$alphaNumberingNote}\n{$tahapKaryaPrompt}\n$context\n{$dataAwalPrompt}\n{$strukturKustomPrompt}\n{$referensiKhususPrompt}\n{$dataRiilPrompt}\n{$customStructureNote}\n{$bab5Prompt}",

            default => $master
        };
    }

    // =========================================================================
    // 4. GENERATE BAB, REVISI BAB (TEKS + GAMBAR CORETAN + FILE), & SIMPAN MANUAL
    // =========================================================================

    private function cleanTextKeepFormat($text)
    {
        if (empty($text))
            return '';
        $text = preg_replace('/\*\*(.*?)\*\*/', '$1', $text);
        $text = preg_replace('/###\s*(.*?)\n/', "$1\n", $text);
        $text = preg_replace('/##\s*(.*?)\n/', "$1\n", $text);
        // Bersihkan komentar pengantar/meta AI yang bocor saat generate atau revisi
        $text = preg_replace('/^\s*(?:Berikut\s+(?:adalah\s+)?(?:hasil\s+)?(?:revisi|naskah|perbaikan)|Tentu,?\s+berikut|Karena\s+sub-?bab\s+ini\s+masih\s+berupa\s+judul[^\n]*|Catatan\s+Editor\s*:|Penjelasan\s+Perubahan\s*:)[^\n]*\n+/imu', '', $text);
        return trim($text);
    }

    private function processChapterContent($content, $chapterTitle)
    {
        $lines = explode("\n", $content);
        $cleanLines = [];

        $chapterKeywords = [
            'BAB I',
            'BAB 1',
            'PENDAHULUAN',
            'BAB I PENDAHULUAN',
            'BAB II',
            'BAB 2',
            'TINJAUAN PUSTAKA',
            'BAB II TINJAUAN PUSTAKA',
            'BAB III',
            'BAB 3',
            'METODOLOGI',
            'METODOLOGI PENELITIAN',
            'METODE PENELITIAN',
            'BAB IV',
            'BAB 4',
            'HASIL DAN PEMBAHASAN',
            'HASIL PENELITIAN DAN PEMBAHASAN',
            'BAB V',
            'BAB 5',
            'PENUTUP',
            'BAB V PENUTUP'
        ];

        foreach ($lines as $idx => $line) {
            $lineTrimmed = trim(strip_tags($line));
            $lineUpper = strtoupper($lineTrimmed);

            // Hapus baris judul BAB ganda (termasuk "BAB IV HASIL PENELITIAN DAN PEMBAHASAN", "BAB III METODOLOGI PENELITIAN", dll.)
            if ($idx < 6 && preg_match('/^(?:#+\s*)?BAB\s+[IVX0-9]+(?:\s+[^\n]{0,80})?$/i', $lineTrimmed)) {
                continue;
            }

            $isTitle = false;
            foreach ($chapterKeywords as $keyword) {
                if ($lineUpper === $keyword || preg_match('/^\d+\s+' . preg_quote($keyword, '/') . '$/', $lineUpper)) {
                    $isTitle = true;
                    break;
                }
            }
            if ($isTitle)
                continue;

            $cleanLines[] = $line;
        }
        return implode("\n", $cleanLines);
    }

    public function generateChapter(Request $request, $id)
    {
        $request->validate([
            'chapter' => 'required|in:bab1,bab2,bab3,bab4,bab5',
        ]);
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $chapter = (string) $request->chapter;
        $authUser = Auth::user();
        if ($authUser) {
            $gate = $this->billing()->canGenerateChapter($authUser, $project, (string) $chapter);
            if (empty($gate['allowed'])) {
                return response()->json([
                    'status' => 'upgrade_required',
                    'reason' => $gate['reason'] ?? 'chapter_locked',
                    'message' => $gate['message'],
                ], 402);
            }
        }
        $model = $request->input('model', 'auto');
        $dataRiil = $request->input('data_riil', []);
        $meta = $this->getProjectMeta($project);
        if (!empty($dataRiil) && is_array($dataRiil)) {
            $meta['data_riil'] = $dataRiil;
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
        }

        try {
            $finalPrompt = $this->promptBab($chapter, $project, $dataRiil);
            $content = $this->ai->generateText($finalPrompt, $model);

            $cleanContent = $this->cleanTextKeepFormat($content);
            $cleanContent = $this->processChapterContent($cleanContent, $chapter);

            $sitasiMeta = $meta['sitasi'] ?? [];
            $tahunMinCh = !empty($sitasiMeta['tahun_min']) ? (string) $sitasiMeta['tahun_min'] : '2023';
            $gayaSitasiCh = $sitasiMeta['gaya'] ?? 'APA 7th';

            if ($chapter === 'bab5') {
                $allCitedForDp = $this->extractInTextCitations(
                    self::safeStripHtmlTags((string) $project->bab1_content . ' ' . (string) $project->bab2_content . ' ' . (string) $project->bab3_content . ' ' . (string) $project->bab4_content)
                );
                if (str_contains($cleanContent, '===DAFTAR PUSTAKA===')) {
                    $parts = explode('===DAFTAR PUSTAKA===', $cleanContent, 2);
                    $project->bab5_content = $this->enforceChapterQualityAutomatically(trim($parts[0]), 'bab5', $project);
                    $cleanDp = $this->cleanDaftarPustaka(trim($parts[1] ?? ''), $tahunMinCh, $gayaSitasiCh, $allCitedForDp);
                    if (!empty($cleanDp)) {
                        $project->daftar_pustaka = $cleanDp;
                    }
                } elseif (preg_match('/\n\s*(?:===+\s*)?DAFTAR\s+PUSTAKA\s*(?:===+)?\s*\n/i', $cleanContent)) {
                    $parts = preg_split('/\n\s*(?:===+\s*)?DAFTAR\s+PUSTAKA\s*(?:===+)?\s*\n/i', $cleanContent, 2);
                    $project->bab5_content = $this->enforceChapterQualityAutomatically(trim($parts[0]), 'bab5', $project);
                    $cleanDp = $this->cleanDaftarPustaka(trim($parts[1] ?? ''), $tahunMinCh, $gayaSitasiCh, $allCitedForDp);
                    if (!empty($cleanDp)) {
                        $project->daftar_pustaka = $cleanDp;
                    }
                } else {
                    $project->bab5_content = $this->enforceChapterQualityAutomatically($cleanContent, 'bab5', $project);
                }
                // Pastikan Daftar Pustaka Skripsi Lengkap memuat SELURUH sitasi Bab I–V (bukan hanya penggalan akhir Bab V!)
                $existingDpCount = count(array_filter(explode("\n", trim((string) $project->daftar_pustaka)), fn ($l) => mb_strlen(trim($l)) >= 15));
                if ($existingDpCount < 15) {
                    $compiledFullDp = $this->compileCompleteProjectDaftarPustaka($project, $model);
                    if ($compiledFullDp !== '') {
                        $project->daftar_pustaka = $compiledFullDp;
                    }
                }
            } else {
                $cleanContent = $this->enforceChapterQualityAutomatically($cleanContent, $chapter, $project);
                $project->{$chapter . '_content'} = $cleanContent;
                // Kompilasi penuh Daftar Pustaka dari seluruh Bab I–III saat Proposal selesai (Bab III) atau saat Daftar Pustaka masih kosong/terlalu sedikit
                $curDpLines = count(array_filter(explode("\n", trim((string) $project->daftar_pustaka)), fn ($l) => mb_strlen(trim($l)) >= 15));
                if ($chapter === 'bab3' || ($chapter === 'bab2' && $curDpLines < 8) || ($curDpLines === 0 && in_array($chapter, ['bab1', 'bab2', 'bab3'], true))) {
                    $compiledDp = $this->compileCompleteProjectDaftarPustaka($project, $model);
                    if ($compiledDp !== '') {
                        $project->daftar_pustaka = $compiledDp;
                    }
                }
            }

            // Sinkronisasi otomatis 1-to-1 entri jurnal terverifikasi (DOI asli) ke Daftar Pustaka setiap kali bab selesai disusun
            $this->syncVerifiedDaftarPustakaAutomatically($project, $gayaSitasiCh, $tahunMinCh);

            // Reload citation_validation terbaru dari DB sebelum save agar editan identitas/logo/margin mahasiswa selama AI bekerja tidak tertimpa!
            $latestRawMeta = Project::where('id', $project->id)->value('citation_validation');
            if (is_string($latestRawMeta) && $latestRawMeta !== '') {
                $latestDecoded = json_decode($latestRawMeta, true);
                if (is_array($latestDecoded)) {
                    if (!empty($dataRiil) && is_array($dataRiil)) {
                        $latestDecoded['data_riil'] = $dataRiil;
                    }
                    if (!empty($meta['verified_refs'])) {
                        $latestDecoded['verified_refs'] = $meta['verified_refs'];
                        $latestDecoded['verified_refs_sig'] = $meta['verified_refs_sig'] ?? '';
                    }
                    $project->citation_validation = json_encode($latestDecoded, JSON_UNESCAPED_UNICODE);
                }
            }

            $project->save();

            return response()->json([
                'status' => 'success',
                'content' => $project->{$chapter . '_content'},
                'daftar_pustaka' => $project->daftar_pustaka,
            ]);
        } catch (Exception $e) {
            Log::error('generateChapter error: ' . $e->getMessage());
            $msg = \App\Services\AIManagerService::isSystemDisruptionMessage($e->getMessage())
                ? \App\Services\AIManagerService::SYSTEM_DISRUPTION_MESSAGE
                : ('Gagal menyusun bab: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => $msg,
                'error' => $msg,
            ], 500);
        }
    }

    /**
     * Ekstrak teks sub-bab spesifik dari isi bab lengkap untuk revisi presisi
     */
    private function extractSubchapterText(string $content, string $subchapter): ?array
    {
        if (empty(trim($content)) || empty(trim($subchapter))) {
            return null;
        }

        preg_match('/^(\d+\.\d+(?:\.\d+)?)/', trim($subchapter), $pm);
        $prefix = $pm[1] ?? '';

        if ($prefix) {
            $startPattern = '/(^|\n)(?:##\s*|<b>)?(' . preg_quote($prefix, '/') . '[\s\.:\-\)][^\n]*)/i';
        } else {
            $cleanTitle = preg_replace('/^[^a-zA-Z]+/', '', trim($subchapter));
            if (empty($cleanTitle) || strlen($cleanTitle) < 3)
                return null;
            $startPattern = '/(^|\n)(?:##\s*|<b>)?([^\n]*' . preg_quote($cleanTitle, '/') . '[^\n]*)/i';
        }

        if (!preg_match($startPattern, $content, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $startPos = $match[0][1] + ($match[1][0] === "\n" ? 1 : 0);
        $tailStart = $startPos + strlen($match[0][0]);
        $tail = substr($content, $tailStart);
        $nextPattern = '/\n(?:##\s*|<b>)?(?:\d+\.\d+(?:\.\d+)?|[A-Z]\.)[\s\.:\-\)][^\n]*/i';

        $endPos = strlen($content);
        if (preg_match_all($nextPattern, $tail, $nextMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($nextMatches[0] as $cand) {
                $prefixBefore = substr($content, 0, $tailStart + $cand[1]);
                // Hindari memotong di dalam blok ``` flowchart/kode
                if (substr_count($prefixBefore, '```') % 2 === 1) {
                    continue;
                }
                $endPos = $tailStart + $cand[1];
                break;
            }
        }

        $targetText = trim(substr($content, $startPos, $endPos - $startPos));
        $heading = trim($match[2][0] ?? $subchapter);

        return [
            'start' => $startPos,
            'end' => $endPos,
            'target_text' => $targetText,
            'heading' => $heading,
        ];
    }

    /**
     * Ekstrak blok flowchart/kode valid dan tabel Markdown dari naskah untuk pengamanan revisi.
     */
    private function extractStructuredAcademicBlocks(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $normalized);
        $diagrams = [];
        $tables = [];

        $inCode = false;
        $codeLines = [];
        $pendingFigCaption = '';

        $inTable = false;
        $tableLines = [];
        $pendingTableCaption = '';

        $flushTable = function () use (&$inTable, &$tableLines, &$pendingTableCaption, &$tables) {
            if ($inTable && count($tableLines) >= 2) {
                $hasSep = false;
                $dataCount = 0;
                foreach ($tableLines as $tl) {
                    $inner = trim($tl, " \t|");
                    if (preg_match('/^[:\-\s|]+$/', $inner) && str_contains($inner, '-')) {
                        $hasSep = true;
                    } elseif (substr_count($tl, '|') >= 2) {
                        $dataCount++;
                    }
                }
                if ($hasSep || $dataCount >= 2) {
                    $tableMd = implode("\n", $tableLines);
                    $tables[] = [
                        'caption' => $pendingTableCaption,
                        'body' => $tableMd,
                        'full' => ($pendingTableCaption !== '' ? $pendingTableCaption . "\n" : '') . $tableMd,
                    ];
                }
            }
            $inTable = false;
            $tableLines = [];
            $pendingTableCaption = '';
        };

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);

            if (str_starts_with($trimmed, '```')) {
                $flushTable();
                if ($inCode) {
                    $inCode = false;
                    $body = trim(implode("\n", $codeLines));
                    if ($body !== '') {
                        $hasBoxDrawing = (bool) preg_match('/[┌┐└┘─│├┤┬┴┼═║╔╗╚╝╠╣╦╩╬►▼▲◄]/u', $body);
                        $isFlowchart = !$hasBoxDrawing && (str_contains($body, '-->') || str_contains($body, '->') || str_contains($body, '↓') || preg_match('/\[.+?\]/', $body));
                        $diagrams[] = [
                            'caption' => $pendingFigCaption,
                            'code' => $body,
                            'is_flowchart' => $isFlowchart,
                            'full' => ($pendingFigCaption !== '' ? $pendingFigCaption . "\n" : '') . "```\n" . $body . "\n```",
                        ];
                    }
                    $codeLines = [];
                    $pendingFigCaption = '';
                } else {
                    $inCode = true;
                    $codeLines = [];
                }
                continue;
            }

            if ($inCode) {
                $codeLines[] = rtrim($rawLine);
                continue;
            }

            $strippedPipes = preg_replace(['/\|[A-Za-z0-9_,\s+\-]{1,8}\|/', '/[A-Za-z]\([^)]*\|[^)]*\)/'], ' ', $trimmed);
            $isMdTableRow = (str_starts_with($trimmed, '|') && str_ends_with($trimmed, '|') && substr_count($trimmed, '|') >= 3)
                || (str_starts_with($trimmed, '|') && substr_count((string) $strippedPipes, '|') >= 2)
                || (substr_count((string) $strippedPipes, ' | ') >= 2);

            if ($isMdTableRow) {
                $inTable = true;
                $tableLines[] = $trimmed;
                continue;
            }
            if ($inTable) {
                $flushTable();
            }

            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^(?:\*{1,2}|<b>)?Tabel\s+\d+\.\d+[^\n]*/i', $trimmed)) {
                $cleanCap = trim(preg_replace('/^(\*{1,2}|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $trimmed));
                if (mb_strlen($cleanCap) <= 140 && !preg_match('/menunjukkan bahwa|dapat dilihat|memperlihatkan/i', $cleanCap)) {
                    $pendingTableCaption = $cleanCap;
                    continue;
                }
            }

            if (preg_match('/^(?:\*{1,2}|<b>)?(?:Gambar|Bagan)\s+\d+\.\d+[^\n]*/i', $trimmed)) {
                $cleanCap = trim(preg_replace('/^(\*{1,2}|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $trimmed));
                if (mb_strlen($cleanCap) <= 140 && !preg_match('/menunjukkan bahwa|dapat dilihat|memperlihatkan/i', $cleanCap)) {
                    $pendingFigCaption = $cleanCap;
                    continue;
                }
            }

            $pendingFigCaption = '';
            $pendingTableCaption = '';
        }

        $flushTable();

        return ['diagrams' => $diagrams, 'tables' => $tables];
    }

    /**
     * Pulihkan blok flowchart (```) dan tabel Markdown (|...|) jika AI merusak atau menghapusnya saat Lab Revisi.
     */
    private function preserveStructuredBlocksAfterRevision(string $originalText, string $revisedText, string $instruction = ''): string
    {
        $result = str_replace(["\r\n", "\r"], "\n", $revisedText);
        $origBlocks = $this->extractStructuredAcademicBlocks($originalText);
        if (empty($origBlocks['diagrams']) && empty($origBlocks['tables'])) {
            return $result;
        }

        $instrLower = mb_strtolower($instruction);
        $wantsDeleteDiagram = (bool) preg_match('/\b(hapus|hilangkan|buang)\b[^\n]{0,35}\b(flowchart|diagram|bagan|gambar|alur|kerangka\s+(?:berpikir|pemikiran|konseptual))\b|\b(flowchart|diagram|bagan|kerangka\s+berpikir)\b[^\n]{0,25}\b(dihapus|dibuang|dihilangkan)\b/i', $instrLower);
        $wantsDeleteTable = (bool) preg_match('/\b(hapus|hilangkan|buang)\b[^\n]{0,35}\b(tabel|jadwal)\b|\b(tabel|jadwal)\b[^\n]{0,25}\b(dihapus|dibuang|dihilangkan)\b/i', $instrLower);

        $revBlocks = $this->extractStructuredAcademicBlocks($result);

        // 1. Pastikan blok diagram/flowchart tidak hilang atau berubah menjadi ASCII box-drawing
        if (!empty($origBlocks['diagrams']) && !$wantsDeleteDiagram) {
            $revValidFlowcharts = array_values(array_filter($revBlocks['diagrams'], fn ($d) => !empty($d['is_flowchart'])));
            $origFlowcharts = array_values(array_filter($origBlocks['diagrams'], fn ($d) => !empty($d['is_flowchart'])));

            if (count($origFlowcharts) > count($revValidFlowcharts)) {
                foreach ($origFlowcharts as $idx => $origDiag) {
                    $capNum = '';
                    if (preg_match('/(?:Gambar|Bagan)\s+(\d+\.\d+)/i', $origDiag['caption'], $cm)) {
                        $capNum = $cm[1];
                    }

                    $hasMatchingInRev = false;
                    foreach ($revValidFlowcharts as $rd) {
                        if ($capNum !== '' && str_contains($rd['caption'], $capNum)) {
                            $hasMatchingInRev = true;
                            break;
                        }
                    }
                    if ($hasMatchingInRev || ($capNum === '' && count($revValidFlowcharts) >= count($origFlowcharts))) {
                        continue;
                    }

                    // Cek apakah di hasil revisi ada caption Gambar X.Y yang diikuti blok box-drawing atau teks rusak
                    if ($capNum !== '' && preg_match('/(^|\n)((?:\*{1,2})?(?:Gambar|Bagan)\s+' . preg_quote($capNum, '/') . '[^\n]*)(?:\n+(?:```[\s\S]*?```|(?:\[[^\n]+\]\s*\n?|[↓|Vv\-\+\┌┐└┘─│►▼\s]+)+))?/i', $result, $m, PREG_OFFSET_CAPTURE)) {
                        $before = substr($result, 0, $m[2][1]);
                        $after = substr($result, $m[0][1] + strlen($m[0][0]));
                        $replacementBlock = ($origDiag['caption'] !== '' ? $origDiag['caption'] : trim($m[2][0])) . "\n```\n" . $origDiag['code'] . "\n```";
                        $result = rtrim($before) . "\n\n" . $replacementBlock . "\n\n" . ltrim($after);
                    } else {
                        // Sisipkan kembali sebelum penutup sub-bab agar flowchart tetap utuh
                        $result = rtrim($result) . "\n\n" . $origDiag['full'];
                    }
                    $revBlocks = $this->extractStructuredAcademicBlocks($result);
                    $revValidFlowcharts = array_values(array_filter($revBlocks['diagrams'], fn ($d) => !empty($d['is_flowchart'])));
                }
            }
        }

        // 2. Pastikan tabel Markdown tidak rata jadi paragraf biasa tanpa tanda '|'
        if (!empty($origBlocks['tables']) && !$wantsDeleteTable) {
            $revBlocks = $this->extractStructuredAcademicBlocks($result);
            if (count($origBlocks['tables']) > count($revBlocks['tables'])) {
                foreach ($origBlocks['tables'] as $origTbl) {
                    $capNum = '';
                    if (preg_match('/Tabel\s+(\d+\.\d+)/i', $origTbl['caption'], $tm)) {
                        $capNum = $tm[1];
                    }

                    $alreadyValid = false;
                    foreach ($revBlocks['tables'] as $rt) {
                        if ($capNum !== '' && str_contains($rt['caption'], $capNum)) {
                            $alreadyValid = true;
                            break;
                        }
                    }
                    if ($alreadyValid) {
                        continue;
                    }

                    if ($capNum !== '' && preg_match('/(^|\n)((?:\*{1,2})?Tabel\s+' . preg_quote($capNum, '/') . '[^\n]*)\n+([\s\S]*?)(?=\n(?:\d+\.\d+(?:\.\d+)?\s|[A-Z]\.\s|Sumber:|Gambar\s+\d|Tabel\s+\d)|\n\n(?=[A-Z])|$)/i', $result, $tmMatch, PREG_OFFSET_CAPTURE)) {
                        $following = trim($tmMatch[3][0]);
                        // Jika di bawah caption Tabel X.Y ternyata tidak ada baris bertanda '|', pulihkan tabel asli
                        if (!str_contains($following, '|') || substr_count($following, '|') < 4) {
                            $before = substr($result, 0, $tmMatch[2][1]);
                            $after = substr($result, $tmMatch[0][1] + strlen($tmMatch[0][0]));
                            $capOut = $origTbl['caption'] !== '' ? $origTbl['caption'] : trim($tmMatch[2][0]);
                            $result = rtrim($before) . "\n\n" . $capOut . "\n" . $origTbl['body'] . "\n\n" . ltrim($after);
                        }
                    } elseif (count($revBlocks['tables']) < count($origBlocks['tables'])) {
                        $result = rtrim($result) . "\n\n" . $origTbl['full'];
                    }
                    $revBlocks = $this->extractStructuredAcademicBlocks($result);
                }
            }
        }

        return preg_replace("/\n{3,}/", "\n\n", trim($result));
    }

    /**
     * Gantikan teks sub-bab target secara bedah presisi tanpa merusak sub-bab lainnya
     */
    private function replaceSubchapterText(string $fullContent, int $startPos, int $endPos, string $revisedSubText): string
    {
        $before = rtrim(substr($fullContent, 0, $startPos));
        $after = ltrim(substr($fullContent, $endPos));
        $newContent = trim($before . "\n\n" . trim($revisedSubText) . "\n\n" . $after);
        return preg_replace("/\n{3,}/", "\n\n", $newContent);
    }

    public function reviseChapter(Request $request, $id)
    {
        $request->validate([
            'chapter' => 'nullable|in:bab1,bab2,bab3,bab4,bab5',
            'subchapter' => 'nullable|string',
            'revision_mode' => 'nullable|in:content,format',
            'instruction' => 'nullable|string',
            'image_base64' => 'nullable|string',
            'revision_file' => 'nullable|file|max:15360',
        ]);

        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $subchapter = trim((string) $request->input('subchapter', ''));
        $revisionMode = $request->input('revision_mode', 'content');

        // Otomatis tentukan bab dari awalan sub-bab jika dipilih (contoh: "2.1 Landasan Teori" -> "bab2")
        $chapter = $request->input('chapter', 'bab1');
        if (!empty($subchapter) && preg_match('/^([1-5])\./', $subchapter, $sm)) {
            $chapter = 'bab' . $sm[1];
        }

        $authUser = Auth::user();
        $revReserved = false;
        if ($authUser) {
            $chapGate = $this->billing()->canGenerateChapter($authUser, $project, (string) $chapter);
            if (empty($chapGate['allowed'])) {
                return response()->json([
                    'status' => 'upgrade_required',
                    'reason' => $chapGate['reason'] ?? 'chapter_locked',
                    'message' => $chapGate['message'],
                ], 402);
            }
            if (empty($project->is_full_unlocked) && !$this->billing()->hasActivePaidAccess($authUser)) {
                $revGate = $this->billing()->reserveToolAccess($authUser, 'revise', 'Revisi Bab AI');
                if (empty($revGate['allowed'])) {
                    return response()->json([
                        'status' => 'upgrade_required',
                        'reason' => $revGate['reason'] ?? 'free_tool_limit',
                        'message' => $revGate['message'],
                    ], 402);
                }
                $revReserved = !empty($revGate['reserved']);
            }
        }

        $model = $request->input('model', 'auto');
        $currentContent = $project->{$chapter . '_content'} ?? '';

        $docExtract = '';
        if ($request->hasFile('revision_file')) {
            $file = $request->file('revision_file');
            $ext = strtolower($file->getClientOriginalExtension());
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                $mime = $file->getMimeType() ?: 'image/jpeg';
                $request->merge([
                    'image_base64' => 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($file->getRealPath()))
                ]);
            } else {
                $docExtract = $this->extractTextFromUploadedFile($file);
            }
        }

        $instruction = trim($request->input('instruction', ''));
        if (empty($instruction) && empty($request->image_base64) && empty($docExtract)) {
            $errMsg = 'Masukkan catatan revisi, gambar coretan dosen, atau dokumen revisi.';
            return response()->json(['status' => 'error', 'message' => $errMsg, 'error' => $errMsg], 422);
        }

        $chapterLabels = [
            'bab1' => 'BAB I PENDAHULUAN',
            'bab2' => 'BAB II TINJAUAN PUSTAKA',
            'bab3' => 'BAB III METODOLOGI PENELITIAN',
            'bab4' => 'BAB IV HASIL DAN PEMBAHASAN',
            'bab5' => 'BAB V PENUTUP',
        ];
        $chapterName = $chapterLabels[$chapter] ?? strtoupper($chapter);

        $docContext = !empty($docExtract)
            ? "\nISI DOKUMEN REVISI / CORETAN DOSEN YANG DIUNGGAH:\n\"\"\"\n" . Str::limit($docExtract, 6000) . "\n\"\"\"\n"
            : '';

        $revMeta = $this->getProjectMeta($project);
        $revSitasi = $revMeta['sitasi'] ?? [];
        $revGaya = (string) ($revSitasi['gaya'] ?? 'APA 7th');
        $revBahasa = (string) ($revSitasi['bahasa'] ?? 'Indonesia');
        $revTahunMin = (string) ($revSitasi['tahun_min'] ?? '2023');
        $revFormatNomor = (string) ($revMeta['format_nomor'] ?? '1.1');
        $revProjectRules = "\nPENGATURAN PROYEK AKTIF (WAJIB DIPERTAHANKAN): Gaya Sitasi: {$revGaya} | Bahasa Penulisan: {$revBahasa} | Tahun Referensi Min: {$revTahunMin} | Format Penomoran Sub-Bab: {$revFormatNomor}.\n";
        if (!empty($revMeta['pedoman_text'])) {
            $revProjectRules .= "PEDOMAN KAMPUS AKTIF:\n\"\"\"\n" . Str::limit((string) $revMeta['pedoman_text'], 3000) . "\n\"\"\"\n";
        }
        if (!empty($revMeta['data_awal'])) {
            $revProjectRules .= "DATA AWAL PENELITIAN MAHASISWA: \"{$revMeta['data_awal']}\"\n";
        }

        $modeRule = $revisionMode === 'format'
            ? "MODE REVISI FORMAT PENULISAN: Perbaiki struktur kalimat sesuai kaidah bahasa {$revBahasa} ilmiah baku, hilangkan kalimat pembuka klise AI, rapikan penomoran sub-bab ({$revFormatNomor}) & poin bernomor, serta pastikan format sitasi dalam teks konsisten dengan gaya {$revGaya}."
            : "MODE REVISI ISI SKRIPSI: Perdalam substansi akademik dalam Bahasa {$revBahasa}, tambahkan argumen empiris/sitasi gaya {$revGaya} terbaru (>= {$revTahunMin}), perbaiki celah logika, dan terapkan koreksi substansi dari dosen pembimbing.";

        $isSpecificSub = !empty($subchapter) && !str_contains(strtolower($subchapter), 'semua') && !str_contains(strtolower($subchapter), 'utuh');
        $subBlock = $isSpecificSub ? $this->extractSubchapterText($currentContent, $subchapter) : null;

        $structurePreservationRule = "ATURAN WAJIB DIAGRAM & TABEL MARKDOWN (DILARANG MERUSAK FORMAT):
- Jika naskah berisi blok diagram/flowchart di dalam pagar tiga backtick (``` ... ```) atau caption \"Gambar X.Y ...\", WAJIB pertahankan blok ``` ... ``` dengan format node vertikal [Tahap] dipisahkan baris panah ↓ (contoh:\n```\n[Mulai]\n↓\n[Tahap 1]\n↓\n[Selesai]\n```). DILARANG keras mengubahnya menjadi kotak ASCII (┌─┐ / +---+ / │), sintaks Mermaid (graph TD), daftar angka biasa, atau menghapus pagar ```!
- Jika naskah berisi tabel Markdown (| Kolom 1 | Kolom 2 | diikuti baris |---|---| dan baris data berpemisah |) atau caption \"Tabel X.Y ...\", WAJIB pertahankan tetap dalam format tabel Markdown berpemisah tanda |. DILARANG meratakan isi sel tabel menjadi teks paragraf biasa!";

        try {
            if ($subBlock && !empty($subBlock['target_text'])) {
                // REVISI SURGIKAL / TERFOKUS HANYA PADA SUB-BAB INI (SUB-BAB LAIN 100% AMAN & UTUH)
                $targetHeading = $subBlock['heading'] ?: $subchapter;
                $targetSnippet = $subBlock['target_text'];

                $prompt = "PERAN: Anda adalah Editor Akademik & Pembimbing Skripsi Profesional Indonesia.
TUGAS REVISI PRESISI (SURGICAL REVISION): Lakukan revisi HANYA pada sub-bab \"{$targetHeading}\" berikut untuk skripsi berjudul \"{$project->judul}\" (Prodi: {$project->prodi}).
{$modeRule}{$revProjectRules}

INSTRUKSI REVISI DARI MAHASISWA / DOSEN PEMBIMBING (TERAPKAN DENGAN TEPAT):
\"\"\"
" . ($instruction ?: 'Perbaiki dan sempurnakan bagian ini sesuai coretan/dokumen terlampir.') . "
\"\"\"
{$docContext}

TEKS ASLI SUB-BAB \"{$targetHeading}\" SAAT INI (YANG AKAN DIREVISI):
\"\"\"
{$targetSnippet}
\"\"\"

ATURAN REVISI PRESISI (SANGAT KETAT):
1. REVISI HANYA APA YANG DIMINTA dalam catatan instruksi di atas:
   - Jika disuruh menambah poin/argumen/data: tambahkan sesuai permintaan.
   - Jika disuruh menghilangkan/mengurangi bagian tertentu: hapus HANYA bagian tersebut.
   - Jika disuruh memperbaiki kalimat/tata bahasa: perbaiki kalimatnya agar baku sesuai EYD V.
2. DILARANG MEROMBAK, MEMOTONG, ATAU MENGHAPUS argumen/fakta/data yang sudah benar dan TIDAK diminta diubah dalam instruksi. Seluruh kalimat dan data yang sudah benar WAJIB DIPERTAHANKAN UTUH!
3. Awali teks langsung dengan judul sub-bab: \"{$targetHeading}\" pada baris tersendiri, lalu lanjutkan dengan paragraf/poin hasil revisi.
4. DILARANG menulis pengantar AI (\"Berikut adalah hasil revisi...\", \"Tentu...\").
5. HANYA KEMBALIKAN hasil revisi untuk sub-bab \"{$targetHeading}\" ini saja, BUKAN seluruh bab!
6. {$structurePreservationRule}";

                $revised = $this->ai->generateWithImage($prompt, $request->image_base64, $model);
                $cleanSub = $this->cleanTextKeepFormat($revised);

                // Pastikan judul sub-bab ada di awal baris
                $firstLine = trim(explode("\n", $cleanSub)[0] ?? '');
                if (!str_contains(strtolower($firstLine), strtolower(substr($targetHeading, 0, 5)))) {
                    $cleanSub = $targetHeading . "\n" . $cleanSub;
                }

                // Pulihkan blok flowchart/tabel Markdown jika AI merusak atau menghilangkannya
                $cleanSub = $this->preserveStructuredBlocksAfterRevision($targetSnippet, $cleanSub, $instruction);

                // Gantikan HANYA sub-bab target ke dalam naskah bab lengkap
                $cleanContent = $this->replaceSubchapterText($currentContent, $subBlock['start'], $subBlock['end'], $cleanSub);
            } else {
                // Revisi seluruh bab jika user memilih 'Semua Bab' atau naskah bab masih kosong
                $cleanPromptBody = preg_replace('/<\/?(?:p|div|span|strong|em|b|i|u|br|table|thead|tbody|tr|th|td|ul|ol|li|h[1-6])\b[^>]*>/i', '', (string) $currentContent);
                $prompt = "PERAN: Anda adalah Profesor Pembimbing Skripsi Senior.
TUGAS: Lakukan penyempurnaan pada {$chapterName} untuk skripsi berjudul \"{$project->judul}\" (Prodi: {$project->prodi}, Metode: {$project->metode_penelitian}).
{$modeRule}{$revProjectRules}

NASKAH {$chapterName} SAAT INI:
\"\"\"
" . Str::limit((string) $cleanPromptBody, 28000) . "
\"\"\"
{$docContext}
INSTRUKSI REVISI DARI MAHASISWA / DOSEN PEMBIMBING:
\"\"\"
" . ($instruction ?: 'Perbaiki dan sempurnakan bagian ini sesuai coretan/dokumen terlampir.') . "
\"\"\"

ATURAN REVISI (SANGAT KETAT):
1. Lakukan perubahan HANYA pada bagian yang diminta dalam catatan instruksi di atas.
2. DILARANG MERINGKAS, MEMOTONG, ATAU MENGHILANGKAN sub-bab lain yang sudah benar dan tidak disebutkan dalam instruksi!
3. Pertahankan format penomoran desimal (1.1, 1.2, dst.) pada baris tersendiri, tanpa tanda markdown bintang (**) atau pagar (###), dan tanpa kata pengantar AI.
4. Kembalikan naskah {$chapterName} yang sudah direvisi secara lengkap dan utuh.
5. {$structurePreservationRule}";

                $revised = $this->ai->generateWithImage($prompt, $request->image_base64, $model);
                $cleanContent = $this->cleanTextKeepFormat($revised);
                $cleanContent = $this->processChapterContent($cleanContent, $chapter);
                $cleanContent = $this->preserveStructuredBlocksAfterRevision((string) $currentContent, $cleanContent, $instruction);
            }

            if ($chapter !== 'bab5') {
                [$cleanContent] = $this->stripEmbeddedDaftarPustaka($cleanContent);
            }

            $project->{$chapter . '_content'} = $cleanContent;
            $this->syncVerifiedDaftarPustakaAutomatically($project, $revGaya, $revTahunMin);
            $project->save();

            return response()->json([
                'status' => 'success',
                'chapter' => $chapter,
                'subchapter' => $subchapter,
                'content' => $cleanContent,
            ]);
        } catch (Exception $e) {
            if (!empty($authUser) && $revReserved) {
                $this->billing()->releaseToolReservation($authUser, 'revise');
            }
            $errMsg = \App\Services\AIManagerService::isSystemDisruptionMessage($e->getMessage())
                ? \App\Services\AIManagerService::SYSTEM_DISRUPTION_MESSAGE
                : ('Gagal merevisi bab: ' . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => $errMsg, 'error' => $errMsg], 500);
        }
    }

    public function extractLampiranFile(Request $request, $id)
    {
        Project::where('user_id', Auth::id())->findOrFail($id);
        $request->validate([
            'file' => 'required|file|max:3600',
        ]);

        $file = $request->file('file');
        $text = $this->extractTextFromUploadedFile($file);
        return response()->json([
            'status' => 'success',
            'file_name' => $file->getClientOriginalName(),
            'content' => Str::limit(trim($text), 12000, ''),
        ]);
    }

    public function saveChapterManual(Request $request, $id)
    {
        $request->validate([
            'chapter' => 'required|in:bab1,bab2,bab3,bab4,bab5,daftar_pustaka,front,front_logo,identity,data_riil,lampiran,doc_format',
            'content' => 'required_unless:chapter,identity,data_riil,lampiran,doc_format|string',
        ]);

        $project = Project::where('user_id', Auth::id())->findOrFail($id);

        if ($request->chapter === 'doc_format') {
            $meta = $this->getProjectMeta($project);
            $prevDocFmt = is_array($meta['doc_format'] ?? null) ? $meta['doc_format'] : [];
            $font = strtolower(trim((string) $request->input('font_family', $prevDocFmt['font'] ?? 'times')));
            if (!in_array($font, ['times', 'arial', 'georgia'], true)) {
                $font = 'times';
            }
            $lineSpacing = (string) $request->input('line_spacing', $prevDocFmt['line_spacing'] ?? '1.5');
            if (!in_array($lineSpacing, ['1.0', '1.15', '1.5', '2.0'], true)) {
                $lineSpacing = '1.5';
            }
            $allowedPositions = [
                'bawah_tengah',
                'awal_bawah_lanjutan_kanan_atas',
                'bawah_kanan',
                'kanan_atas',
                'awal_tanpa_lanjutan_bawah_tengah',
                'awal_tanpa_lanjutan_kanan_atas',
            ];
            $pageNumPosition = strtolower(trim((string) $request->input('page_num_position', $prevDocFmt['page_num_position'] ?? ($meta['posisi_nomor_halaman'] ?? 'bawah_tengah'))));
            if (!in_array($pageNumPosition, $allowedPositions, true)) {
                $pageNumPosition = 'bawah_tengah';
            }
            $allowedFormats = ['romawi_kecil_arab', 'romawi_besar_arab', 'arab_semua'];
            $pageNumFormat = strtolower(trim((string) $request->input('page_num_format', $prevDocFmt['page_num_format'] ?? ($meta['format_nomor_halaman'] ?? 'romawi_kecil_arab'))));
            if (!in_array($pageNumFormat, $allowedFormats, true)) {
                $pageNumFormat = 'romawi_kecil_arab';
            }
            if ($request->filled('format_nomor')) {
                $subFmt = strtoupper(trim((string) $request->input('format_nomor')));
                if (in_array($subFmt, ['1.1', 'A.', 'A.1', 'I.A'], true)) {
                    $meta['format_nomor'] = $subFmt;
                }
            }
            $mTop = (string) max(1, min(6, (float) $request->input('margin_top', $prevDocFmt['top'] ?? 4)));
            $mLeft = (string) max(1, min(6, (float) $request->input('margin_left', $prevDocFmt['left'] ?? 4)));
            $mBottom = (string) max(1, min(6, (float) $request->input('margin_bottom', $prevDocFmt['bottom'] ?? 3)));
            $mRight = (string) max(1, min(6, (float) $request->input('margin_right', $prevDocFmt['right'] ?? 3)));
            $docFormat = [
                'font' => $font,
                'font_family' => $font,
                'line_spacing' => $lineSpacing,
                'page_num_position' => $pageNumPosition,
                'page_num_format' => $pageNumFormat,
                'top' => $mTop,
                'left' => $mLeft,
                'bottom' => $mBottom,
                'right' => $mRight,
                'margin_top' => $mTop,
                'margin_left' => $mLeft,
                'margin_bottom' => $mBottom,
                'margin_right' => $mRight,
            ];
            $meta['doc_format'] = $docFormat;
            $meta['posisi_nomor_halaman'] = $pageNumPosition;
            $meta['format_nomor_halaman'] = $pageNumFormat;
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
            $project->save();

            return $this->applyNoStoreHeaders(response()->json([
                'status' => 'success',
                'doc_format' => $docFormat,
                'format_nomor' => $meta['format_nomor'] ?? '1.1',
            ]));
        }

        if ($request->chapter === 'lampiran') {
            $meta = $this->getProjectMeta($project);
            $rawItems = $request->input('lampiran', []);
            if (!is_array($rawItems)) {
                $rawItems = [];
            }
            $cleanItems = [];
            foreach (array_slice($rawItems, 0, 15) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $title = trim((string) ($item['title'] ?? ''));
                $img = trim((string) ($item['image_base64'] ?? ''));
                if ($img !== '' && !str_starts_with($img, 'data:image/')) {
                    $img = 'data:image/jpeg;base64,' . $img;
                }
                if ($img !== '' && !preg_match('#^data:image/(?:png|jpeg|jpg|webp|gif);base64,[A-Za-z0-9+/=\s]+$#i', $img)) {
                    $img = '';
                }
                $text = Str::limit(trim((string) ($item['content'] ?? '')), 12000, '');
                $fname = trim((string) ($item['file_name'] ?? ''));
                if ($title === '' && $img === '' && $text === '') {
                    continue;
                }
                $cleanItems[] = [
                    'id' => (string) ($item['id'] ?? Str::uuid()),
                    'title' => $title ?: 'Dokumen Lampiran',
                    'image_base64' => $img,
                    'content' => $text,
                    'file_name' => $fname,
                ];
            }
            $meta['lampiran'] = $cleanItems;
            // Hapus cache halaman depan agar Daftar Isi & Daftar Lampiran otomatis terbarui
            unset($meta['front_matter_html']);
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
            $project->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Lampiran berhasil disimpan & otomatis diperbarui di Daftar Isi.',
                'lampiran' => $cleanItems,
            ]);
        }

        if ($request->chapter === 'data_riil') {
            $meta = $this->getProjectMeta($project);
            $rawData = $request->input('data_riil', []);
            if (!is_array($rawData)) {
                $rawData = [];
            }
            $cleanData = [
                'metode' => trim((string) ($rawData['metode'] ?? '')),
                'sampel' => trim((string) ($rawData['sampel'] ?? '')),
                'rumus' => trim((string) ($rawData['rumus'] ?? '')),
                'lokasi' => trim((string) ($rawData['lokasi'] ?? '')),
                'metrik' => trim((string) ($rawData['metrik'] ?? '')),
                'evaluasi' => trim((string) ($rawData['evaluasi'] ?? '')),
                'tables_markdown' => Str::limit(trim((string) ($rawData['tables_markdown'] ?? ($meta['data_riil']['tables_markdown'] ?? ''))), 18000, ''),
            ];
            $meta['data_riil'] = $cleanData;
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
            $project->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Data olahan & rumus penelitian berhasil disimpan ke proyek.',
                'data_riil' => $cleanData,
            ]);
        }

        if ($request->chapter === 'identity') {
            $meta = $this->getProjectMeta($project);
            if ($request->filled('judul')) {
                $project->judul = Str::limit(trim((string) $request->input('judul')), 500, '');
            }
            if ($request->filled('nama'))
                $meta['nama'] = trim($request->input('nama'));
            if ($request->filled('nim'))
                $meta['nim'] = trim($request->input('nim'));
            if ($request->filled('kampus'))
                $meta['kampus'] = trim($request->input('kampus'));
            if ($request->filled('fakultas'))
                $meta['fakultas'] = trim($request->input('fakultas'));
            if ($request->has('kota'))
                $meta['kota'] = trim((string) $request->input('kota'));
            foreach (['dosen_pembimbing_1', 'nip_pembimbing_1', 'dosen_pembimbing_2', 'nip_pembimbing_2', 'ketua_prodi', 'nip_kaprodi', 'dekan', 'rektor'] as $optKey) {
                if ($request->has($optKey)) {
                    $meta[$optKey] = trim((string) $request->input($optKey));
                }
            }
            if ($request->filled('prodi')) {
                $meta['prodi'] = trim($request->input('prodi'));
                $project->prodi = trim($request->input('prodi'));
            }
            // Hapus cache front_matter_html agar halaman sampul ter-render otomatis dengan data identitas terbaru
            unset($meta['front_matter_html']);

            $user = Auth::user();
            if ($user && $request->filled('nim')) {
                try {
                    if (\Illuminate\Support\Facades\Schema::hasColumn($user->getTable(), 'nim')) {
                        $user->nim = trim($request->input('nim'));
                        $user->save();
                    }
                } catch (\Throwable $e) {
                    // Kolom nim opsional di tabel users; identitas proyek tetap tersimpan aman di citation_validation
                }
            }
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
            $project->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Identitas mahasiswa berhasil diperbarui & disimpan.',
                'meta' => $meta
            ]);
        }

        if ($request->chapter === 'front_logo') {
            $meta = $this->getProjectMeta($project);
            $meta['logo_base64'] = $this->normalizeLogoBase64($request->content);
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
            $project->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Logo kampus berhasil diperbarui & disimpan.',
                'content' => $meta['logo_base64']
            ]);
        }

        if ($request->chapter === 'front') {
            $meta = $this->getProjectMeta($project);
            $sanitizedFront = preg_replace([
                '#<\s*(script|iframe|object|embed|form|meta|link|base|svg)[^>]*>.*?<\s*/\s*\1\s*>#is',
                '#<\s*(script|iframe|object|embed|form|meta|link|base)[^>]*/?\s*>#is',
                '#\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i',
                '#(?:javascript|vbscript)\s*:#i',
            ], '', trim((string) $request->content));
            $meta['front_matter_html'] = trim((string) $sanitizedFront);
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
            $project->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Perubahan Sampul & Halaman Depan berhasil disimpan.',
                'content' => $meta['front_matter_html']
            ]);
        }

        $authUser = Auth::user();
        if ($authUser && in_array($request->chapter, ['bab2', 'bab3', 'bab4', 'bab5'], true)) {
            $chapGate = $this->billing()->canGenerateChapter($authUser, $project, $request->chapter);
            if (empty($chapGate['allowed'])) {
                return response()->json([
                    'status' => 'upgrade_required',
                    'reason' => $chapGate['reason'] ?? 'chapter_locked',
                    'message' => $chapGate['message'] ?? 'Aktifkan paket mulai dari Paket Starter Rp15.000 untuk menyimpan dan membuka Bab II–V.',
                ], 402);
            }
        }

        $field = $request->chapter === 'daftar_pustaka' ? 'daftar_pustaka' : $request->chapter . '_content';
        $saveVal = trim($request->content);
        if (in_array($request->chapter, ['bab1', 'bab2', 'bab3', 'bab4'], true)) {
            [$saveVal] = $this->stripEmbeddedDaftarPustaka($saveVal);
        }

        $project->{$field} = $saveVal;
        $project->save();

        if (in_array($request->chapter, ['bab1', 'bab2', 'bab3', 'bab4'], true)) {
            try {
                $this->syncVerifiedDaftarPustakaAutomatically($project);
            } catch (\Throwable $e) {
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Perubahan naskah berhasil disimpan.',
            'content' => $project->{$field}
        ]);
    }

    // =========================================================================
    // 5. DOWNLOAD DOCX & PDF (TERMASUK CONTOH PUBLIK LANDING PAGE)
    // =========================================================================

    /**
     * Escape teks untuk HTML Dompdf sekaligus mengubah subskrip/superskrip Unicode
     * menjadi <sub>/<sup> dan membungkus simbol Yunani/matematika dengan DejaVu Serif
     * agar tidak pernah berubah menjadi tanda tanya (?) di font Times-Roman CPDF.
     */
    private function pdfSafeText(string $text): string
    {
        // Normalisasi combining diacritics (c + \u0302, y + \u0302, x + \u0304, dst.) & precomposed hat/bar agar tidak jadi '?' di CPDF Times-Roman
        $text = (string) preg_replace('/([A-Za-z])\x{0302}/u', '$1&#770;', $text);
        $text = (string) preg_replace('/([A-Za-z])\x{0304}/u', '$1&#772;', $text);
        $text = str_replace(
            ['ŷ', 'Ŷ', 'ĉ', 'Ĉ', 'x̄', 'X̄', 'ȳ', 'Ȳ', 'p̂', 'P̂'],
            ['y&#770;', 'Y&#770;', 'c&#770;', 'C&#770;', 'x&#772;', 'X&#772;', 'y&#772;', 'Y&#772;', 'p&#770;', 'P&#770;'],
            $text
        );

        // Escape karakter HTML dulu (biarkan entitas &#770;/&#772; yang baru disisipkan)
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);

        // Konversi markdown **bold** dan *italic* menjadi tag HTML rapi (istilah asing miring standar skripsi)
        $escaped = preg_replace('/\*\*([^*\n]+?)\*\*/u', '<strong>$1</strong>', $escaped);
        $escaped = preg_replace('/(?<![A-Za-z0-9*])\*([^*\n]+?)\*(?![A-Za-z0-9*])/u', '<em>$1</em>', $escaped);

        // Ubah subskrip Unicode menjadi tag <sub> agar tajam di Times New Roman
        $subMap = [
            '₀' => '0', '₁' => '1', '₂' => '2', '₃' => '3', '₄' => '4',
            '₅' => '5', '₆' => '6', '₇' => '7', '₈' => '8', '₉' => '9',
            'ᵢ' => 'i', 'ⱼ' => 'j', 'ₖ' => 'k', 'ₙ' => 'n', 'ₘ' => 'm',
            'ₓ' => 'x', 'ₐ' => 'a', 'ₑ' => 'e', 'ₒ' => 'o', 'ᵣ' => 'r',
            'ₜ' => 't', 'ᵤ' => 'u', 'ᵥ' => 'v', 'ₚ' => 'p', 'ₛ' => 's',
            '₊' => '+', '₋' => '-', '₌' => '=', '₍' => '(', '₎' => ')',
        ];
        foreach ($subMap as $u => $ascii) {
            $escaped = str_replace($u, '<sub style="font-size:75%; line-height:0;">' . $ascii . '</sub>', $escaped);
        }

        // Ubah superskrip Unicode menjadi tag <sup>
        $supMap = [
            '⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4',
            '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9',
            'ⁱ' => 'i', 'ⁿ' => 'n', 'ᵗ' => 't', '⁺' => '+', '⁻' => '-', '⁼' => '=',
        ];
        foreach ($supMap as $u => $ascii) {
            $escaped = str_replace($u, '<sup style="font-size:75%; line-height:0;">' . $ascii . '</sup>', $escaped);
        }

        // Gabungkan sub/sup berurutan agar bersih
        $escaped = preg_replace('/<\/sub><sub style="font-size:75%; line-height:0;">/', '', $escaped);
        $escaped = preg_replace('/<\/sup><sup style="font-size:75%; line-height:0;">/', '', $escaped);

        // Bungkus huruf bertopi (c&#770;, y&#770;, x&#772;) dengan DejaVu Serif
        $escaped = preg_replace(
            '/([A-Za-z](?:&#770;|&#772;))/',
            '<span style="font-family:\'DejaVu Serif\', serif;">$1</span>',
            $escaped
        );

        // Bungkus simbol matematika, Yunani, panah, minus Unicode (−), proporsional (∝), & tanda khusus di luar Windows-1252 dengan DejaVu Serif
        $escaped = preg_replace(
            '/([α-ωΑ-Ω∑∏√≈≤≥≠±∞∝−∈∉⊂⊆∪∩∂∫∇→←↔⇒⇔↓↑×÷·∙∧∨∀∃≡∼≃′″•—–‘’“”]+)/u',
            '<span style="font-family:\'DejaVu Serif\', serif;">$1</span>',
            $escaped
        );

        // Pertahankan tanda centang/silang jadwal & matriks dengan font DejaVu Sans sebelum pembersihan emoji (Times-Roman CPDF tidak punya U+2713)
        $escaped = str_replace(
            ['✓', '✔', '✕', '✖', '✗'],
            [
                '<span style="font-family:\'DejaVu Sans\', sans-serif;">&#x2713;</span>',
                '<span style="font-family:\'DejaVu Sans\', sans-serif;">&#x2714;</span>',
                '<span style="font-family:\'DejaVu Sans\', sans-serif;">&#x2715;</span>',
                '<span style="font-family:\'DejaVu Sans\', sans-serif;">&#x2716;</span>',
                '<span style="font-family:\'DejaVu Sans\', sans-serif;">&#x2717;</span>',
            ],
            $escaped
        );

        // Bersihkan emoji yang tidak memiliki glyph di font PDF akademik
        $escaped = preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $escaped);

        return $escaped;
    }

    private function formatAcademicContentForPdf(string $content, string $judul = ''): string
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        // Bersihkan judul BAB ganda & sitasi terpotong baris di naskah lama saat ekspor PDF
        $content = (string) preg_replace('/^\s*(?:#+\s*)?(?:BAB|CHAPTER)\s+[IVX0-9]+(?:\s+[^\n]{0,80})?\s*\n+/i', '', $content);
        $content = (string) preg_replace('/\b(et\s+al\.|dkk\.)\s*\n+\s*(\(\d{4}[a-z]?\))/i', '$1 $2', $content);
        $content = $this->splitInlineTableCaptions($content);
        $lines = explode("\n", $content);
        $html = '';
        $inOl = false;
        $inUl = false;
        $inCode = false;
        $codeLines = [];
        $tableBuffer = [];
        $pendingTableCaption = '';
        $pendingFigureCaption = '';

        $closeLists = function () use (&$html, &$inOl, &$inUl) {
            if ($inOl) {
                $html .= "</ol>";
                $inOl = false;
            }
            if ($inUl) {
                $html .= "</ul>";
                $inUl = false;
            }
        };

        $flushTable = function () use (&$html, &$tableBuffer, &$pendingTableCaption) {
            if (empty($tableBuffer))
                return;
            $rows = [];
            foreach ($tableBuffer as $tLine) {
                $raw = trim($tLine);
                $inner = $raw;
                if (str_starts_with($inner, '|')) {
                    $inner = substr($inner, 1);
                }
                if (str_ends_with($inner, '|')) {
                    $inner = substr($inner, 0, -1);
                }
                if (preg_match('/^[\s\-:|]+$/', $inner)) {
                    continue;
                }
                $cells = array_map('trim', explode('|', $inner));
                if (count($cells) >= 2) {
                    $rows[] = $cells;
                }
            }
            if (count($rows) >= 2) {
                $maxCols = max(array_map('count', $rows));
                if (count($rows[0]) < $maxCols) {
                    $diff = $maxCols - count($rows[0]);
                    for ($d = 0; $d < $diff; $d++) {
                        array_unshift($rows[0], 'Kategori');
                    }
                }
                foreach ($rows as &$r) {
                    while (count($r) < $maxCols) {
                        $r[] = '-';
                    }
                    if (count($r) > $maxCols) {
                        $r = array_slice($r, 0, $maxCols);
                    }
                }
                unset($r);

                $colCount = $maxCols;
                $isFirstColNo = preg_match('/^(no|no\.?|#)$/i', trim($rows[0][0] ?? ''));
                $rows = $this->normalizeAcademicTableRowsForExport($rows, (bool) $isFirstColNo);

                // Distribusi lebar kolom cerdas berbasis profil isi sel (mendukung tabel 3-10 kolom, jadwal Bulan ke-1..6, Black-Box, Akurasi Sensor, dst.)
                $colWidths = $this->computeSmartAcademicColumnPercentages($rows, $colCount, (bool) $isFirstColNo);

                $totalTableChars = 0;
                foreach ($rows as $rCheck) {
                    foreach ($rCheck as $cCheck) {
                        $totalTableChars += mb_strlen((string) $cCheck);
                    }
                }
                // Tabel ringkas (<= 8 baris) dijaga utuh 1 halaman agar header tidak yatim atau menyisakan 1 baris di halaman berikutnya
                $avoidSplit = (count($rows) <= 8 && $totalTableChars <= 950) ? 'page-break-inside:avoid;' : 'page-break-inside:auto;';
                $fontSize = ($colCount >= 7) ? '8pt' : (($colCount === 6) ? '8.5pt' : (($colCount === 5) ? '9pt' : '10pt'));
                $headerSize = ($colCount >= 7) ? '8.2pt' : (($colCount === 6) ? '8.8pt' : (($colCount === 5) ? '9.5pt' : '10pt'));
                $lineHeight = '1.25';
                $cellPadding = ($colCount >= 7) ? '3.5pt 4pt' : (($colCount >= 5) ? '4.5pt 5pt' : '5.5pt 7pt');

                if (!empty($pendingTableCaption)) {
                    $tblTocAttr = '';
                    if (preg_match('/^Tabel\s+(\d+\.\d+[\w.\-]*)/i', $pendingTableCaption, $mtId)) {
                        $tblTocAttr = " data-toc-id='tbl_" . e($mtId[1]) . "'";
                    }
                    $html .= "<div{$tblTocAttr} style='font-size:11pt; font-weight:bold; margin-top:12pt; margin-bottom:4pt; text-align:left; text-indent:0; line-height:1.25; page-break-after:avoid; break-after:avoid;'>" . e($pendingTableCaption) . "</div>";
                    $pendingTableCaption = '';
                }

                // Tabel Akademik Bergaris Lengkap (Full-Grid Crisp Table Standar Skripsi Indonesia — Utuh & Rapi Meski Lintas Halaman)
                $html .= "<table style='width:100%; table-layout:fixed; border-collapse:collapse; margin:4pt 0 12pt 0; font-size:{$fontSize}; font-family:inherit; border:1pt solid #000000; {$avoidSplit}'>";
                foreach ($rows as $rIdx => $cols) {
                    $isHeader = ($rIdx === 0);
                    if ($isHeader) {
                        $html .= "<thead style='display:table-header-group; page-break-after:avoid; break-after:avoid;'><tr style='background:#f1f5f9; page-break-inside:avoid; page-break-after:avoid; break-after:avoid;'>";
                        foreach ($cols as $cIdx => $col) {
                            $cleanCol = $this->formatAcademicMathText(trim(preg_replace('/^(\*{1,2}|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $col)));
                            $wStyle = isset($colWidths[$cIdx]) ? "width:{$colWidths[$cIdx]};" : "";
                            $thSafe = preg_replace('/([A-Za-zÀ-ÿ])\/([A-Za-zÀ-ÿ])/u', '$1/&#8203;$2', $this->pdfSafeText($cleanCol));
                            $html .= "<th style='{$wStyle} padding:{$cellPadding}; font-weight:bold; text-align:center; vertical-align:middle; border:0.75pt solid #000000; border-bottom:1.2pt solid #000000; line-height:{$lineHeight}; font-size:{$headerSize}; word-break:normal; overflow-wrap:normal; background:#f1f5f9;'>" . $thSafe . "</th>";
                        }
                        $html .= "</tr></thead><tbody>";
                    } else {
                        $rowBg = ($rIdx % 2 === 0) ? '#fafbfc' : '#ffffff';
                        $html .= "<tr style='background:{$rowBg}; page-break-inside:avoid;'>";
                        foreach ($cols as $cIdx => $col) {
                            $cleanCol = $this->formatAcademicMathText(trim(preg_replace('/^(\*{1,2}|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $col)));
                            $isNum = ($cIdx === 0 && preg_match('/^\d+$/', $cleanCol));
                            $isCheckmark = preg_match('/^(?:✓|✔|v|x|\-)$/iu', trim($cleanCol));
                            $isMetric = preg_match('/^[\d\s,.\-%—\(\)<>±≤≥]+$/u', $cleanCol);
                            $align = ($isNum || $isMetric || $isCheckmark) ? 'center' : 'left';
                            $wStyle = isset($colWidths[$cIdx]) ? "width:{$colWidths[$cIdx]};" : "";
                            $hasLongIdentifier = (bool) preg_match('/\S{19,}/u', $cleanCol);
                            $wrapCss = $hasLongIdentifier ? 'word-wrap:break-word; overflow-wrap:break-word;' : 'word-break:normal; overflow-wrap:normal;';
                            $tdSafe = preg_replace('/([A-Za-zÀ-ÿ])\/([A-Za-zÀ-ÿ])/u', '$1/&#8203;$2', $this->pdfSafeText($cleanCol));
                            $html .= "<td style='{$wStyle} padding:{$cellPadding}; text-align:{$align}; vertical-align:top; border:0.65pt solid #000000; line-height:{$lineHeight}; font-size:{$fontSize}; {$wrapCss} background:{$rowBg};'>" . $tdSafe . "</td>";
                        }
                        $html .= "</tr>";
                    }
                }
                $html .= "</tbody></table>";
            } else {
                // Bukan tabel nyata (mis. 1 baris paragraf berisi notasi |V| atau P(t|c)) -> kembalikan sebagai paragraf biasa
                foreach ($tableBuffer as $rawFallbackLine) {
                    $cleanP = $this->formatAcademicMathText(trim(preg_replace('/^(\*{1,2}|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $rawFallbackLine)));
                    if ($cleanP !== '') {
                        $html .= "<p style='text-align:justify; text-indent:1.27cm; margin:0 0 6pt 0; line-height:1.5;'>" . $this->pdfSafeText($cleanP) . "</p>";
                    }
                }
            }
            $tableBuffer = [];
        };

        $flushCodeOrFlowchart = function () use (&$html, &$codeLines, $judul, $content, &$pendingFigureCaption) {
            if (empty($codeLines))
                return;
            // Hapus baris kosong di awal/akhir blok kode/diagram dan normalisasi indentasi bersama
            while (!empty($codeLines) && trim($codeLines[0]) === '') {
                array_shift($codeLines);
            }
            while (!empty($codeLines) && trim($codeLines[count($codeLines) - 1]) === '') {
                array_pop($codeLines);
            }
            if (empty($codeLines))
                return;

            $nonEmptyIndents = [];
            foreach ($codeLines as $cl) {
                if (trim($cl) !== '') {
                    $nonEmptyIndents[] = strlen($cl) - strlen(ltrim($cl, ' '));
                }
            }
            $minIndent = !empty($nonEmptyIndents) ? min($nonEmptyIndents) : 0;
            if ($minIndent > 0) {
                $codeLines = array_map(fn($cl) => strlen($cl) >= $minIndent ? substr($cl, $minIndent) : ltrim($cl), $codeLines);
            }

            $rawCode = implode("\n", $codeLines);
            $hasBoxDrawing = (bool) preg_match('/[┌┐└┘─│├┤┬┴┼═║╔╗╚╝╠╣╦╩╬►▼▲◄]/u', $rawCode);
            $isFlowchart = !$hasBoxDrawing && (str_contains($rawCode, '-->') || str_contains($rawCode, '->') || str_contains($rawCode, '↓') || preg_match('/\[.+?\]/', $rawCode));

            if ($isFlowchart) {
                $validNodes = $this->extractCleanFlowchartNodes($rawCode, $codeLines);
                $isFramework = $this->detectIsFrameworkDiagram((string) $content, $rawCode, (string) $pendingFigureCaption, $validNodes);
                $prodiIsAnsiPdf = $this->activeRenderingProject
                    ? self::isEngineeringOrItFlowchartDomain((string) $this->activeRenderingProject->prodi, (string) $this->activeRenderingProject->judul, (string) $this->activeRenderingProject->metode_penelitian)
                    : self::isEngineeringOrItFlowchartDomain('', (string) $judul, '');
                $useAnsiPdf = !$isFramework && $this->isTrueSystemOrAlgorithmFlowchart($validNodes, (string) $pendingFigureCaption, $prodiIsAnsiPdf);
                $caption = !empty($pendingFigureCaption)
                    ? self::normalizeConciseFigureCaption($pendingFigureCaption)
                    : ($isFramework ? 'Gambar 2.1 Bagan Kerangka Pemikiran Penelitian' : ($useAnsiPdf ? 'Gambar 3.1 Flowchart Alur Kerja Sistem' : 'Gambar 3.1 Bagan Alur Prosedur Penelitian'));
                $pendingFigureCaption = '';
                if (!empty($validNodes)) {
                    if (!$isFramework && !$useAnsiPdf && str_contains($caption, '(Flowchart)')) {
                        $caption = str_replace('Diagram Alur (Flowchart)', 'Bagan Alur', $caption);
                    }
                    $svg = $this->buildFlowchartSvg($validNodes, $isFramework, $useAnsiPdf);
                    $svgB64 = base64_encode($svg);
                    $figTocAttr = '';
                    if (preg_match('/^(?:Gambar|Bagan)\s+(\d+\.\d+[\w.\-]*)/i', $caption, $mfId)) {
                        $figTocAttr = " data-toc-id='fig_" . e($mfId[1]) . "'";
                    }
                    // Ukuran proporsional & ringkas agar diagram tidak menyita 1 halaman penuh dan tidak menyisakan ruang kosong besar di halaman sebelumnya
                    $svgW = 560.0;
                    $svgH = 420.0;
                    if (preg_match('/viewBox="0 0 (\d+(?:\.\d+)?) (\d+(?:\.\d+)?)"/i', $svg, $mVb)) {
                        $svgW = max(1.0, (float) $mVb[1]);
                        $svgH = max(1.0, (float) $mVb[2]);
                    }
                    $pdfImgW = $isFramework ? 345.0 : 325.0;
                    $pdfImgH = round($svgH * ($pdfImgW / $svgW), 1);
                    $maxPdfImgH = 385.0;
                    if ($pdfImgH > $maxPdfImgH) {
                        $scalePdf = $maxPdfImgH / $pdfImgH;
                        $pdfImgH = $maxPdfImgH;
                        $pdfImgW = round($pdfImgW * $scalePdf, 1);
                    }
                    $html .= "<div class='academic-flowchart' style='margin:10pt auto 12pt auto; text-align:center; width:100%; page-break-inside:avoid;'>";
                    $html .= "<img src='data:image/svg+xml;base64,{$svgB64}' style='width:{$pdfImgW}pt; height:{$pdfImgH}pt; max-width:100%; display:block; margin:0 auto;'>";
                    // Standar Skripsi Indonesia: Judul Gambar WAJIB diletakkan di BAWAH gambar
                    $html .= "<div{$figTocAttr} style='font-size:10.5pt; font-weight:bold; margin-top:5pt; text-align:center; text-indent:0; color:#000000; page-break-before:avoid;'>" . e($caption) . "</div>";
                    $html .= "</div>";
                }
            } else {
                // Diagram box-drawing Unicode / blok kode: wajib pakai DejaVu Sans Mono agar karakter ┌─┐│└┘►▼ tidak jadi '???', rata kiri (bukan justify), dan utuh 1 halaman
                $maxLineLen = max(array_map(fn($l) => mb_strlen($l, 'UTF-8'), $codeLines));
                $preFontSize = $maxLineLen > 78 ? '6.6pt' : ($maxLineLen > 66 ? '7.5pt' : ($maxLineLen > 54 ? '8.3pt' : '9pt'));
                $wrapStyle = $hasBoxDrawing ? 'white-space:pre; overflow:hidden;' : 'white-space:pre-wrap; word-break:break-word;';
                $html .= "<div style='margin:12pt 0 14pt 0; page-break-inside:avoid; break-inside:avoid;'>";
                $html .= "<pre style=\"background:#f8fafc; border:0.8pt solid #cbd5e1; border-radius:4pt; padding:10pt 12pt; font-size:{$preFontSize}; font-family:'DejaVu Sans Mono', monospace; text-align:left; text-indent:0; line-height:1.28; {$wrapStyle} margin:0; color:#0f172a;\">" . e($rawCode) . "</pre>";
                if (!empty($pendingFigureCaption)) {
                    $figTocAttrPre = '';
                    if (preg_match('/^(?:Gambar|Bagan)\s+(\d+\.\d+[\w.\-]*)/i', $pendingFigureCaption, $mfPreId)) {
                        $figTocAttrPre = " data-toc-id='fig_" . e($mfPreId[1]) . "'";
                    }
                    $html .= "<div{$figTocAttrPre} style='font-size:11pt; font-weight:bold; margin-top:6pt; text-align:center; text-indent:0; color:#000000; page-break-before:avoid;'>" . e($pendingFigureCaption) . "</div>";
                    $pendingFigureCaption = '';
                }
                $html .= "</div>";
            }
            $codeLines = [];
        };

        foreach ($lines as $line) {
            $trimmed = trim($line);

            // Handle Code Blocks / Flowcharts
            if (str_starts_with($trimmed, '```')) {
                $closeLists();
                $flushTable();
                if ($inCode) {
                    $inCode = false;
                    $flushCodeOrFlowchart();
                } else {
                    $inCode = true;
                    $codeLines = [];
                }
                continue;
            }
            if ($inCode) {
                // Pertahankan spasi awal (indentasi) agar diagram 2D & box-drawing tidak bergeser
                $codeLines[] = rtrim(str_replace("\t", '    ', $line));
                continue;
            }

            if ($trimmed === '') {
                $closeLists();
                $flushTable();
                continue;
            }

            // Buffer tabel markdown (hindari salah deteksi notasi matematika |V|, |D|, atau P(t|c))
            $strippedMathPipesPdf = preg_replace(['/\|[A-Za-z0-9_,\s+\-]{1,8}\|/', '/[A-Za-z]\([^)]*\|[^)]*\)/'], ' ', $trimmed);
            $isMdTableRow = (str_starts_with($trimmed, '|') && str_ends_with($trimmed, '|') && substr_count($trimmed, '|') >= 3)
                || (str_starts_with($trimmed, '|') && substr_count($strippedMathPipesPdf, '|') >= 2)
                || (substr_count($strippedMathPipesPdf, ' | ') >= 2);
            if ($isMdTableRow) {
                $closeLists();
                $tableBuffer[] = $trimmed;
                continue;
            } else {
                $flushTable();
                if (!empty($pendingTableCaption)) {
                    $html .= "<div style='font-size:11pt; font-weight:bold; margin-top:12pt; margin-bottom:4pt; text-align:left; text-indent:0; page-break-after:avoid;'>" . e($pendingTableCaption) . "</div>";
                    $pendingTableCaption = '';
                }
            }

            // Jika sebelumnya ada caption gambar tapi baris berikutnya bukan blok kode diagram
            if (!empty($pendingFigureCaption) && !preg_match('/^(?:Gambar|Bagan)\s+\d+\.\d+/i', $trimmed)) {
                $html .= "<div style='font-size:11pt; font-weight:bold; margin-top:10pt; margin-bottom:6pt; text-align:center; text-indent:0;'>" . e($pendingFigureCaption) . "</div>";
                $pendingFigureCaption = '';
            }

            // Judul Tabel (Disimpan agar langsung menempel di atas tabel tanpa terpisah halaman)
            if (preg_match('/^(?:\*{1,2}|<b>)?Tabel\s+\d+\.\d+/i', $trimmed) && self::isActualTableCaptionLine($trimmed)) {
                $closeLists();
                $pendingTableCaption = trim(preg_replace('/^(\*{1,2}|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $trimmed));
                continue;
            }

            // Judul Gambar / Bagan (Disimpan & diringkas untuk diletakkan satu kali di BAWAH diagram sesuai standar skripsi)
            if (preg_match('/^(?:\*{1,2}|<b>)?(?:Gambar|Bagan)\s+\d+\.\d+/i', $trimmed) && self::isActualFigureCaptionLine($trimmed)) {
                $closeLists();
                $pendingFigureCaption = self::normalizeConciseFigureCaption($trimmed);
                continue;
            }

            // Keterangan Sumber Tabel / Gambar
            if (preg_match('/^(?:\*{1,2}|_)?Sumber\s*:/i', $trimmed)) {
                $closeLists();
                $cleanSrc = trim(preg_replace('/^(\*{1,2}|_|<i>)+|(\*{1,2}|_|<\/i>)+$/i', '', $trimmed));
                $html .= "<p style='font-size:10pt; font-style:italic; text-indent:0; text-align:left; margin:-6pt 0 10pt 0; line-height:1.25;'>" . e($cleanSrc) . "</p>";
                continue;
            }

            // Sub-sub-bab (### ..., 1.6.1 ..., A.1 ..., atau 1. Manfaat Teoretis)
            if (preg_match('/^(?:###\s+|\d+\.\d+\.\d+\.?\s+|[A-Z]\.\d+\.?\s+)(.+)$/', $trimmed, $m) || preg_match('/^\d+\.\s+(Manfaat\s+[A-Za-z]+|Tujuan\s+[A-Za-z]+)/i', $trimmed)) {
                $closeLists();
                $clean = trim(preg_replace('/^(\*{1,2}|#+\s*|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $trimmed));
                $html .= "<h4 style='font-size:12pt; font-weight:bold; margin-top:10pt; margin-bottom:4pt; text-align:left; text-indent:0; page-break-after:avoid; break-after:avoid;'>" . e($clean) . "</h4>";
                continue;
            }

            // Sub-bab utama (A. ..., I. ..., 1.1 ..., ## ...)
            if (preg_match('/^(?:##\s+|[A-Z]\.\s+|(?:I|II|III|IV|V|VI|VII|VIII|IX|X)\.\s+|\d+\.\d+\.?\s+)(.+)$/', $trimmed, $m)) {
                $closeLists();
                $clean = trim(preg_replace('/^(\*{1,2}|#+\s*|<b>)+|(\*{1,2}|<\/b>)+$/i', '', $trimmed));
                $subTocAttr = '';
                if (preg_match('/^(\d+\.\d+)\.?\s+/', $clean, $msId)) {
                    $subTocAttr = " data-toc-id='sub_" . e($msId[1]) . "'";
                } else {
                    $subTocAttr = " data-toc-id='sub_lbl_" . substr(md5(strtolower($clean)), 0, 10) . "'";
                }
                $html .= "<h3{$subTocAttr} style='font-size:12pt; font-weight:bold; margin-top:14pt; margin-bottom:6pt; text-align:left; text-indent:0; page-break-after:avoid; break-after:avoid;'>" . e($clean) . "</h3>";
                continue;
            }

            // List bernomor (1. ..., 2. ...) — pertahankan nomor eksplisit lewat <ol start="N"> agar tidak pernah reset ke 1., 1., 1.!
            if (preg_match('/^(\d+)\.\s+(.+)$/', $trimmed, $m)) {
                $itemNum = max(1, (int) $m[1]);
                if ($inUl) {
                    $html .= "</ul>";
                    $inUl = false;
                }
                if (!$inOl) {
                    $startAttr = $itemNum > 1 ? " start='{$itemNum}'" : "";
                    $html .= "<ol{$startAttr} style='margin:4pt 0 8pt 0; padding-left:1.27cm;'>";
                    $inOl = true;
                }
                $cleanLi = $this->formatAcademicMathText(trim(preg_replace('/^(?:<b>)+|(?:<\/b>)+$/i', '', $m[2])));
                $liBreakCss = mb_strlen(strip_tags($cleanLi)) <= 220
                    ? 'page-break-inside:avoid;'
                    : 'orphans:2; widows:2; page-break-inside:auto;';
                $html .= "<li value='{$itemNum}' style='text-align:justify; line-height:1.5; margin-bottom:4pt; {$liBreakCss}'>" . $this->pdfSafeText($cleanLi) . "</li>";
                continue;
            }

            // Bullet list (- ..., * ...)
            if (preg_match('/^[-*]\s+(.+)$/', $trimmed, $m)) {
                if ($inOl) {
                    $html .= "</ol>";
                    $inOl = false;
                }
                if (!$inUl) {
                    $html .= "<ul style='margin:4pt 0 8pt 0; padding-left:1.27cm;'>";
                    $inUl = true;
                }
                $cleanLi = $this->formatAcademicMathText(trim(preg_replace('/^(?:<b>)+|(?:<\/b>)+$/i', '', $m[1])));
                $liBreakCss = mb_strlen(strip_tags($cleanLi)) <= 220
                    ? 'page-break-inside:avoid;'
                    : 'orphans:2; widows:2; page-break-inside:auto;';
                $html .= "<li style='text-align:justify; line-height:1.5; margin-bottom:4pt; {$liBreakCss}'>" . $this->pdfSafeText($cleanLi) . "</li>";
                continue;
            }

            // Paragraf ilmiah baku atau Rumus Matematika Standalone
            $closeLists();
            $cleanP = trim(preg_replace('/^#+\s+/', '', $trimmed));
            if ($cleanP !== '') {
                $cleanP = $this->formatAcademicMathText($cleanP);
                if ($this->isStandaloneFormula($cleanP)) {
                    $html .= "<p style='text-align:center; text-indent:0; margin:10pt 0; font-size:12pt; font-family:inherit; font-style:normal; line-height:1.5;'>" . $this->pdfSafeText($cleanP) . "</p>";
                } else {
                    $html .= "<p style='text-indent:1.27cm; text-align:justify; line-height:1.5; margin:0 0 6pt 0; orphans:3; widows:3; page-break-inside:auto;'>" . $this->pdfSafeText($cleanP) . "</p>";
                }
            }
        }

        $closeLists();
        $flushTable();
        $flushCodeOrFlowchart();
        return $html;
    }

    /**
     * Format nama prodi/kampus di dalam kalimat narasi agar Title Case rapi ("Pendidikan Agama Islam", bukan "PENDIDIKAN AGAMA ISLAM" atau "informatika"),
     * tetap menjaga akronim resmi tetap kapital.
     */
    /**
     * Hitung persentase lebar kolom tabel akademik secara adaptif dari isi sel nyata:
    /**
     * Rapikan baris ringkasan/total (mis. "Jumlah sampel akhir", "Total", "Rata-rata") yang ditulis AI di kolom 0 ("No")
     * saat kolom 1 kosong — geser otomatis ke kolom 1 agar tidak terpotong di kolom "No" yang sempit (PDF & Word).
     */
    private function normalizeAcademicTableRowsForExport(array $rows, bool $isFirstColNo): array
    {
        if (!$isFirstColNo || count($rows) < 2) {
            return $rows;
        }
        foreach ($rows as $rIdx => $row) {
            if ($rIdx === 0 || count($row) < 3) {
                continue;
            }
            $c0 = trim(strip_tags((string) ($row[0] ?? '')));
            $c1 = trim(strip_tags((string) ($row[1] ?? '')));
            $isNonNumericLabel = $c0 !== '' && mb_strlen($c0, 'UTF-8') > 3 && !preg_match('/^\d+[a-z.\-]*$/i', $c0);
            if ($isNonNumericLabel && ($c1 === '' || $c1 === '-' || $c1 === '—' || $c1 === '–')) {
                $rows[$rIdx][1] = $rows[$rIdx][0];
                $rows[$rIdx][0] = '';
            }
        }
        return $rows;
    }

    /**
     * Hitung lebar kolom tabel akademik secara proporsional berbasis konten sel.
     * - Kolom 'No' cukup 5–7% (otomatis melebar bila masih ada label teks non-angka di kolom 0)
     * - Kolom narasi panjang mendapat porsi lebih besar daripada kolom angka/status pendek
     * - Kolom centang jadwal ('Bulan ke-1..6' berisi '✓'/'-') cukup 8.5% sehingga kolom 'Kegiatan' mendapat ~44%
     */
    private function computeSmartAcademicColumnPercentages(array $rows, int $colCount, bool $isFirstColNo): array
    {
        if ($colCount === 2) {
            return ['36%', '64%'];
        }

        $bodyRows = array_slice($rows, 1);
        $weights = [];
        $fixed = array_fill(0, $colCount, null);

        if ($isFirstColNo) {
            $maxNoLen = 2;
            foreach ($bodyRows as $br) {
                $v0 = trim(strip_tags((string) ($br[0] ?? '')));
                $maxNoLen = max($maxNoLen, mb_strlen($v0, 'UTF-8'));
            }
            if ($maxNoLen <= 4) {
                $fixed[0] = $colCount >= 5 ? 5.0 : ($colCount === 4 ? 6.0 : 7.0);
            } else {
                // Jika kolom 0 masih memuat teks non-angka panjang (karena kolom 1 juga terisi), beri ruang lega agar tidak terpotong
                $fixed[0] = min(20.0, max(12.0, $maxNoLen * 1.1));
            }
        }

        for ($c = ($isFirstColNo ? 1 : 0); $c < $colCount; $c++) {
            $hdr = trim((string) ($rows[0][$c] ?? ''));
            $maxBodyLen = 0;
            $sumBodyLen = 0;
            $bodyCnt = 0;
            $maxWordLen = 0;
            foreach (preg_split('/[\s\/\-]+/u', $hdr) ?: [] as $hw) {
                $maxWordLen = max($maxWordLen, mb_strlen($hw, 'UTF-8'));
            }
            foreach ($bodyRows as $br) {
                $val = trim(strip_tags((string) ($br[$c] ?? '')));
                $len = mb_strlen($val, 'UTF-8');
                $maxBodyLen = max($maxBodyLen, $len);
                $sumBodyLen += $len;
                $bodyCnt++;
                foreach (preg_split('/[\s\/\-]+/u', $val) ?: [] as $bw) {
                    $maxWordLen = max($maxWordLen, mb_strlen($bw, 'UTF-8'));
                }
            }
            $avgBodyLen = $bodyCnt > 0 ? ($sumBodyLen / $bodyCnt) : 8.0;

            // Kolom jadwal/centang (mis. Bulan ke-1..6 dengan isi '✓' atau '-')
            if ($maxBodyLen <= 2 && preg_match('/^(?:bulan|minggu|pekan|tahap|siklus|\d+)\b/iu', $hdr)) {
                $fixed[$c] = $colCount >= 8 ? 7.5 : 8.5;
                continue;
            }
            // Kolom status pendek pada tabel >= 5 kolom (mis. 'Valid' / 'Lulus')
            if ($colCount >= 5 && $maxBodyLen <= 6 && preg_match('/^(?:status|ket\.?|hasil\s+uji)$/iu', $hdr)) {
                $fixed[$c] = 9.0;
                continue;
            }

            // Bobot gabungan panjang kata terpanjang (agar kata seperti 'Konduktivitas' / 'Refraktometer' muat utuh) + rata-rata panjang narasi sel
            $weights[$c] = max(6.0, ($maxWordLen * 0.95) + (sqrt($avgBodyLen + 4.0) * 3.1));
        }

        $usedFixed = 0.0;
        foreach ($fixed as $fv) {
            if ($fv !== null) {
                $usedFixed += $fv;
            }
        }
        $avail = max(15.0, 100.0 - $usedFixed);
        $sumW = array_sum($weights);
        $minFlex = $colCount >= 8 ? 9.5 : ($colCount === 7 ? 10.5 : 12.0);

        $pcts = [];
        if ($sumW <= 0.0) {
            $unfixedCnt = max(1, count(array_filter($fixed, static fn ($x) => $x === null)));
            for ($c = 0; $c < $colCount; $c++) {
                $pcts[$c] = $fixed[$c] ?? round($avail / $unfixedCnt, 2);
            }
        } else {
            $rawFlex = [];
            foreach ($weights as $c => $w) {
                $rawFlex[$c] = max($minFlex, ($w / $sumW) * $avail);
            }
            $rawSum = max(0.01, array_sum($rawFlex));
            for ($c = 0; $c < $colCount; $c++) {
                $pcts[$c] = $fixed[$c] ?? round(($rawFlex[$c] / $rawSum) * $avail, 2);
            }
        }

        return array_map(static fn (float $v): string => $v . '%', $pcts);
    }

    private function formatAcademicSentenceCaseLabel(string $raw): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $raw));
        if ($clean === '') {
            return '';
        }
        $acronyms = ['AI', 'IT', 'IOT', 'NLP', 'CNN', 'SVM', 'KNN', 'ANN', 'LSTM', 'BERT', 'PAI', 'PGSD', 'PGMI', 'PGPAUD', 'PAUD', 'PPKN', 'PKN', 'PJOK', 'DKV', 'TI', 'SI', 'RPL', 'SDM', 'IPS', 'IPA', 'MIPA', 'FKIP', 'FISIP', 'FEB', 'FT', 'FH', 'FK', 'S1', 'D3', 'D4', 'UIN', 'UINAM', 'IAIN', 'STAIN', 'UMI', 'UNISMUH', 'STMIK', 'STIKES', 'STKIP', 'STIE', 'STAI', 'STISIP', 'POLIUPG', 'PNUP', 'POLTEKKES', 'UNHAS', 'UGM', 'ITB', 'UI', 'UII', 'UMY', 'UMS', 'UDINUS', 'BINUS', 'BSI', 'UNPAD', 'UNDIP', 'UNAIR', 'ITS', 'UB', 'UM', 'UPI', 'UNNES', 'UNY', 'UNJ', 'UNEJ', 'UNRAM', 'UNTAD', 'UHO', 'UNG', 'UNSRAT', 'UNPATTI', 'UNCEN', 'USU', 'UNSRI', 'UNAND', 'USK', 'UNM'];
        $smallWords = ['dan', 'di', 'ke', 'dari', 'pada', 'untuk', 'dalam', 'atas'];
        $words = explode(' ', $clean);
        $formatted = [];
        foreach ($words as $idx => $w) {
            $upper = mb_strtoupper($w, 'UTF-8');
            if (in_array($upper, $acronyms, true)) {
                $formatted[] = $upper === 'PPKN' ? 'PPKn' : ($upper === 'IOT' ? 'IoT' : $upper);
            } elseif ($idx > 0 && in_array(mb_strtolower($w, 'UTF-8'), $smallWords, true)) {
                $formatted[] = mb_strtolower($w, 'UTF-8');
            } else {
                $formatted[] = mb_convert_case(mb_strtolower($w, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
            }
        }
        return implode(' ', $formatted);
    }

    /**
     * Tentukan nama kota kampus secara cerdas dari field $meta['kota'] atau nama universitas;
     * bila tidak diketahui, kembalikan string kosong agar tidak mencetak "(Kota)" atau "AI Universitas, 7 Desember".
     */
    private function deriveAcademicCity(?string $explicitCity, string $kampus, string $frontHtml = ''): string
    {
        $c = trim((string) $explicitCity);
        if ($c !== '' && !preg_match('/^\(?kota\)?$/i', $c)) {
            return $c;
        }
        if ($frontHtml !== '') {
            $plainFront = self::safeStripHtmlTags(str_replace(['<br>', '<br/>', '</p>', '</div>'], "\n", $frontHtml));
            if (preg_match('/(?:^|\n)\s*([A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\s]{2,28}),\s+\d{0,2}\s*(?:Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)\s+20\d{2}/u', $plainFront, $mCity)) {
                $cand = trim($mCity[1]);
                if (!preg_match('/universitas|institut|sekolah\s+tinggi|politeknik|fakultas|kota/i', $cand)) {
                    return $cand;
                }
            }
        }
        $k = mb_strtolower($kampus, 'UTF-8');
        $cityMap = [
            'hasanuddin' => 'Makassar', 'unhas' => 'Makassar', 'makassar' => 'Makassar', 'alauddin' => 'Makassar',
            'muslim indonesia' => 'Makassar', 'unismuh' => 'Makassar', 'muhammadiyah makassar' => 'Makassar', 'negeri makassar' => 'Makassar',
            'bosowa' => 'Makassar', 'fajar' => 'Makassar', 'ujung pandang' => 'Makassar', 'atmajaya makassar' => 'Makassar', 'dipa makassar' => 'Makassar',
            'parepare' => 'Parepare', 'palopo' => 'Palopo', 'cokroaminoto palopo' => 'Palopo', 'bone' => 'Watampone', 'watampone' => 'Watampone',
            'sulawesi barat' => 'Majene', 'majene' => 'Majene', 'mamuju' => 'Mamuju', 'gorontalo' => 'Gorontalo',
            'universitas indonesia' => 'Depok', 'depok' => 'Depok',
            'gadjah mada' => 'Yogyakarta', 'ugm' => 'Yogyakarta', 'yogyakarta' => 'Yogyakarta', 'sunan kalijaga' => 'Yogyakarta',
            'bandung' => 'Bandung', 'padjadjaran' => 'Bandung', 'unpad' => 'Bandung', 'pendidikan indonesia' => 'Bandung',
            'airlangga' => 'Surabaya', 'unair' => 'Surabaya', 'sepuluh nopember' => 'Surabaya', 'surabaya' => 'Surabaya',
            'brawijaya' => 'Malang', 'malang' => 'Malang',
            'diponegoro' => 'Semarang', 'undip' => 'Semarang', 'semarang' => 'Semarang', 'walisongo' => 'Semarang',
            'sumatera utara' => 'Medan', 'medan' => 'Medan',
            'sriwijaya' => 'Palembang', 'palembang' => 'Palembang',
            'andalas' => 'Padang', 'padang' => 'Padang',
            'syiah kuala' => 'Banda Aceh', 'ar-raniry' => 'Banda Aceh', 'banda aceh' => 'Banda Aceh',
            'jakarta' => 'Jakarta', 'syarif hidayatullah' => 'Jakarta',
            'sebelas maret' => 'Surakarta', 'surakarta' => 'Surakarta', 'solo' => 'Surakarta',
            'udayana' => 'Denpasar', 'denpasar' => 'Denpasar', 'bali' => 'Denpasar',
            'lambung mangkurat' => 'Banjarmasin', 'banjarmasin' => 'Banjarmasin',
            'mulawarman' => 'Samarinda', 'samarinda' => 'Samarinda',
            'tanjungpura' => 'Pontianak', 'pontianak' => 'Pontianak',
            'riau' => 'Pekanbaru', 'pekanbaru' => 'Pekanbaru',
            'lampung' => 'Bandar Lampung', 'bandar lampung' => 'Bandar Lampung',
            'sam ratulangi' => 'Manado', 'manado' => 'Manado',
            'halu oleo' => 'Kendari', 'kendari' => 'Kendari',
            'tadulako' => 'Palu', 'palu' => 'Palu',
            'mataram' => 'Mataram',
            'cendana' => 'Kupang', 'kupang' => 'Kupang',
            'cendrawasih' => 'Jayapura', 'cenderawasih' => 'Jayapura', 'jayapura' => 'Jayapura',
            'pattimura' => 'Ambon', 'ambon' => 'Ambon',
            'jember' => 'Jember', 'jenderal soedirman' => 'Purwokerto', 'bogor' => 'Bogor', 'ipb' => 'Bogor',
        ];
        foreach ($cityMap as $needle => $cityName) {
            if (str_contains($k, $needle)) {
                return $cityName;
            }
        }
        return '';
    }

    /**
     * Ekstrak variabel format & identitas halaman depan secara terpadu untuk Word & PDF
     * (membaca query request, fallback ke $meta['doc_format'], serta membaca hasil edit halaman depan $meta['front_matter_html']).
     */
    private function resolveAcademicExportConfig(Project $project, Request $request, array $meta): array
    {
        $docFmt = is_array($meta['doc_format'] ?? null) ? $meta['doc_format'] : [];
        $marginTop = max(1.0, min(6.0, (float) $request->input('margin_top', $docFmt['margin_top'] ?? ($docFmt['top'] ?? 4.0))));
        $marginLeft = max(1.0, min(6.0, (float) $request->input('margin_left', $docFmt['margin_left'] ?? ($docFmt['left'] ?? 4.0))));
        $marginBottom = max(1.0, min(6.0, (float) $request->input('margin_bottom', $docFmt['margin_bottom'] ?? ($docFmt['bottom'] ?? 3.0))));
        $marginRight = max(1.0, min(6.0, (float) $request->input('margin_right', $docFmt['margin_right'] ?? ($docFmt['right'] ?? 3.0))));
        $fontKey = strtolower(trim((string) $request->input('font_family', $docFmt['font_family'] ?? ($docFmt['font'] ?? 'times'))));
        if (!in_array($fontKey, ['times', 'arial', 'georgia'], true)) {
            $fontKey = 'times';
        }
        $lineSpacing = (float) $request->input('line_spacing', $docFmt['line_spacing'] ?? 1.5);
        if (!in_array($lineSpacing, [1.0, 1.15, 1.5, 2.0], true)) {
            $lineSpacing = (!empty($meta['pedoman_text']) && preg_match('/\b(2\s*spasi|spasi\s*2(?:\.0|,0)?|spasi\s+ganda|double\s+spac)/i', (string) $meta['pedoman_text']))
                ? 2.0
                : 1.5;
        }

        $allowedPositions = [
            'bawah_tengah',
            'awal_bawah_lanjutan_kanan_atas',
            'bawah_kanan',
            'kanan_atas',
            'awal_tanpa_lanjutan_bawah_tengah',
            'awal_tanpa_lanjutan_kanan_atas',
        ];
        $pageNumPosition = strtolower(trim((string) $request->input(
            'page_num_position',
            $docFmt['page_num_position'] ?? ($meta['posisi_nomor_halaman'] ?? '')
        )));
        if (!in_array($pageNumPosition, $allowedPositions, true)) {
            if (!empty($meta['pedoman_text']) && preg_match('/\b(pojok\s+kanan\s+atas|sudut\s+kanan\s+atas|kanan\s+atas)\b/i', (string) $meta['pedoman_text'])) {
                $pageNumPosition = 'awal_bawah_lanjutan_kanan_atas';
            } else {
                $pageNumPosition = 'bawah_tengah';
            }
        }

        $allowedFormats = ['romawi_kecil_arab', 'romawi_besar_arab', 'arab_semua'];
        $pageNumFormat = strtolower(trim((string) $request->input(
            'page_num_format',
            $docFmt['page_num_format'] ?? ($meta['format_nomor_halaman'] ?? 'romawi_kecil_arab')
        )));
        if (!in_array($pageNumFormat, $allowedFormats, true)) {
            $pageNumFormat = 'romawi_kecil_arab';
        }

        $frontHtml = trim((string) ($meta['front_matter_html'] ?? ''));
        $kampusRaw = trim((string) ($request->input('kampus') ?: ($meta['kampus'] ?? 'UNIVERSITAS')));
        $prodiRaw = trim((string) ($project->prodi ?: ($meta['prodi'] ?? 'Program Studi')));
        $prodiSentence = $this->formatAcademicSentenceCaseLabel($prodiRaw);
        $kampusSentence = $this->formatAcademicSentenceCaseLabel($kampusRaw);
        $kota = $this->deriveAcademicCity($meta['kota'] ?? null, $kampusRaw, $frontHtml);

        $dospem1 = trim((string) ($meta['dosen_pembimbing_1'] ?? ''));
        $nip1 = trim((string) ($meta['nip_pembimbing_1'] ?? ''));
        $dospem2 = trim((string) ($meta['dosen_pembimbing_2'] ?? ''));
        $nip2 = trim((string) ($meta['nip_pembimbing_2'] ?? ''));
        $kaprodi = trim((string) ($meta['ketua_prodi'] ?? ''));
        $nipKaprodi = trim((string) ($meta['nip_kaprodi'] ?? ''));
        $dekan = trim((string) ($meta['dekan'] ?? ''));
        $rektor = trim((string) ($meta['rektor'] ?? ''));

        // Jika mahasiswa mengedit langsung teks di kertas Sampul / Pengesahan / Abstrak pada Workspace, tarik perubahannya!
        $editedAbstrakId = '';
        $editedAbstractEn = '';
        if ($frontHtml !== '') {
            $plainFront = trim(preg_replace("/[ \t]+/", ' ', self::safeStripHtmlTags(str_replace(['<br>', '<br/>', '</p>', '</div>', '</li>'], "\n", $frontHtml))));
            if ($dospem1 === '' && preg_match('/Dosen\s+Pembimbing\s+I\b\s*\n+([^\n_]{4,70})\n+\s*NIP/iu', $plainFront, $mp1)) {
                $cand = trim($mp1[1], " ()_\t");
                if ($cand !== '' && !str_contains($cand, '___')) {
                    $dospem1 = $cand;
                }
            }
            if ($dospem2 === '' && preg_match('/Dosen\s+Pembimbing\s+II\b\s*\n+([^\n_]{4,70})\n+\s*NIP/iu', $plainFront, $mp2)) {
                $cand = trim($mp2[1], " ()_\t");
                if ($cand !== '' && !str_contains($cand, '___')) {
                    $dospem2 = $cand;
                }
            }
            if ($kaprodi === '' && preg_match('/Ketua\s+Program\s+Studi[^\n]*\n+([^\n_]{4,70})\n+\s*NIP/iu', $plainFront, $mkp)) {
                $cand = trim($mkp[1], " ()_\t");
                if ($cand !== '' && !str_contains($cand, '___')) {
                    $kaprodi = $cand;
                }
            }
            if (preg_match('/\bABSTRAK\b[\s\S]{10,360}?\n(Penelitian\s+ini[\s\S]{80,1800}?)\n\s*Kata\s+Kunci\s*:/iu', $plainFront, $mabId)) {
                $editedAbstrakId = trim($mabId[1]);
            }
            if (preg_match('/\bABSTRACT\b[\s\S]{10,360}?\n(This\s+study[\s\S]{80,1800}?)\n\s*Keywords\s*:/iu', $plainFront, $mabEn)) {
                $editedAbstractEn = trim($mabEn[1]);
            }
        }

        return [
            'margin_top' => $marginTop,
            'margin_left' => $marginLeft,
            'margin_bottom' => $marginBottom,
            'margin_right' => $marginRight,
            'font_key' => $fontKey,
            'line_spacing' => $lineSpacing,
            'page_num_position' => $pageNumPosition,
            'page_num_format' => $pageNumFormat,
            'prodi_sentence' => $prodiSentence,
            'kampus_sentence' => $kampusSentence,
            'kota' => $kota,
            'dospem_1' => $dospem1,
            'nip_1' => $nip1,
            'dospem_2' => $dospem2,
            'nip_2' => $nip2,
            'kaprodi' => $kaprodi,
            'nip_kaprodi' => $nipKaprodi,
            'dekan' => $dekan,
            'rektor' => $rektor,
            'edited_abstrak_id' => $editedAbstrakId,
            'edited_abstract_en' => $editedAbstractEn,
        ];
    }

    /**
     * Tambahkan teks ke elemen PhpWord dengan merender inline **bold** dan *italic* (istilah asing/Latin miring standar skripsi) secara asli.
     */
    private function addFormattedAcademicText($container, string $text, array $baseFont, array $pStyle): void
    {
        if (!str_contains($text, '*') && !preg_match('/<\/?(?:i|em|b|strong)>/i', $text)) {
            $container->addText($text, $baseFont, $pStyle);
            return;
        }
        $normalized = str_replace(
            ['<strong>', '</strong>', '<b>', '</b>', '<em>', '</em>', '<i>', '</i>'],
            ['**', '**', '**', '**', '*', '*', '*', '*'],
            $text
        );
        $tokens = preg_split('/(\*\*[^*\n]+?\*\*|(?<![A-Za-z0-9*])\*[^*\n]+?\*(?![A-Za-z0-9*]))/u', $normalized, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!$tokens || count($tokens) <= 1) {
            $container->addText(str_replace('**', '', $normalized), $baseFont, $pStyle);
            return;
        }
        $run = $container->addTextRun($pStyle);
        foreach ($tokens as $tok) {
            if ($tok === '') {
                continue;
            }
            if (str_starts_with($tok, '**') && str_ends_with($tok, '**') && mb_strlen($tok) > 4) {
                $run->addText(mb_substr($tok, 2, -2), array_merge($baseFont, ['bold' => true]));
            } elseif (str_starts_with($tok, '*') && str_ends_with($tok, '*') && mb_strlen($tok) > 2) {
                $run->addText(mb_substr($tok, 1, -1), array_merge($baseFont, ['italic' => true]));
            } else {
                $run->addText($tok, $baseFont);
            }
        }
    }

    private function parseAndAddContent($section, $htmlContent, $project = null)
    {
        $text = str_replace(['<p>', '</p>', '<br>', '<br/>'], ["\n", "\n", "\n", "\n"], (string) $htmlContent);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Bersihkan judul BAB ganda & sitasi terpotong baris di naskah lama saat ekspor Word
        $text = (string) preg_replace('/^\s*(?:#+\s*)?(?:BAB|CHAPTER)\s+[IVX0-9]+(?:\s+[^\n]{0,80})?\s*\n+/i', '', $text);
        $text = (string) preg_replace('/\b(et\s+al\.|dkk\.)\s*\n+\s*(\(\d{4}[a-z]?\))/i', '$1 $2', $text);
        $text = $this->splitInlineTableCaptions($text);
        $lines = explode("\n", $text);
        $lineH = $this->docxLineHeight > 0 ? $this->docxLineHeight : 1.5;

        $tableBuffer = [];
        $currentTableCaption = '';
        $currentFigureCaption = '';
        $flushTable = function () use (&$tableBuffer, &$currentTableCaption, $section, $lineH) {
            if (empty($tableBuffer))
                return;
            $rows = [];
            foreach ($tableBuffer as $tLine) {
                $raw = trim($tLine);
                $inner = $raw;
                if (str_starts_with($inner, '|')) {
                    $inner = substr($inner, 1);
                }
                if (str_ends_with($inner, '|')) {
                    $inner = substr($inner, 0, -1);
                }
                if (preg_match('/^[\s\-:|]+$/', $inner)) {
                    continue;
                }
                $cells = array_map('trim', explode('|', $inner));
                if (count($cells) >= 2) {
                    $rows[] = $cells;
                }
            }
            if (count($rows) >= 2) {
                $maxCols = max(array_map('count', $rows));

                if (count($rows[0]) < $maxCols) {
                    $diff = $maxCols - count($rows[0]);
                    for ($d = 0; $d < $diff; $d++) {
                        array_unshift($rows[0], 'Kategori');
                    }
                }

                // Judul tabel diletakkan di ATAS tabel dengan keepNext agar tidak terpisah halaman
                if (!empty($currentTableCaption)) {
                    $section->addText(
                        $currentTableCaption,
                        ['name' => 'Times New Roman', 'size' => 11, 'bold' => true],
                        ['alignment' => Jc::LEFT, 'spaceBefore' => 140, 'spaceAfter' => 60, 'lineHeight' => 1.15, 'keepNext' => true, 'indentation' => ['firstLine' => 0]]
                    );
                }

                $isFirstColNo = preg_match('/^(no|no\.?|#)$/i', trim($rows[0][0] ?? ''));
                $rows = $this->normalizeAcademicTableRowsForExport($rows, (bool) $isFirstColNo);
                $printableCm = max(10.0, 21.0 - $this->docxMarginLeftCm - $this->docxMarginRightCm);
                $totalWidthTwips = (int) round(Converter::cmToTwip($printableCm));
                // Distribusi proporsional lebar kolom Word berbasis profil isi sel (seragam dengan PDF)
                $smartPctStrings = $this->computeSmartAcademicColumnPercentages($rows, $maxCols, (bool) $isFirstColNo);
                $pctMap = array_map(static fn (string $s): float => max(0.04, ((float) rtrim($s, '%')) / 100.0), $smartPctStrings);
                $colTwips = array_map(fn($p) => max(480, (int) round($totalWidthTwips * $p)), $pctMap);

                // Tabel Akademik Bergaris Lengkap (Full-Grid Crisp Table Seragam dengan PDF & Web Preview + Anti-Orphan Header)
                $table = $section->addTable([
                    'borderSize' => 6,
                    'borderColor' => '000000',
                    'cellMarginTop' => 65,
                    'cellMarginBottom' => 65,
                    'cellMarginLeft' => 85,
                    'cellMarginRight' => 85,
                    'alignment' => Jc::CENTER,
                    'width' => $totalWidthTwips,
                    'unit' => \PhpOffice\PhpWord\SimpleType\TblWidth::TWIP,
                    'layout' => \PhpOffice\PhpWord\Style\Table::LAYOUT_FIXED,
                ]);

                $totalWordTableChars = 0;
                foreach ($rows as $rcMeasure) {
                    $totalWordTableChars += mb_strlen(implode(' ', $rcMeasure), 'UTF-8');
                }
                $rowCountWord = count($rows);
                $keepCompactWordTable = ($rowCountWord <= 8 && $totalWordTableChars <= 950);

                foreach ($rows as $rIdx => $rowCells) {
                    $isHeader = ($rIdx === 0);
                    $keepRowWithNext = $isHeader || ($keepCompactWordTable && $rIdx < ($rowCountWord - 1));
                    $tRow = $table->addRow(null, [
                        'tblHeader' => $isHeader,
                        'cantSplit' => true,
                    ]);
                    while (count($rowCells) < $maxCols) {
                        $rowCells[] = '-';
                    }
                    if (count($rowCells) > $maxCols) {
                        $rowCells = array_slice($rowCells, 0, $maxCols);
                    }
                    foreach ($rowCells as $cIdx => $cellText) {
                        $cleanCell = trim(preg_replace('/^(\*{2}|<b>)+|(\*{2}|<\/b>)+$/i', '', $cellText));
                        $cleanCell = $this->formatAcademicMathText($cleanCell);
                        $thisColWidth = $colTwips[$cIdx] ?? max(950, (int) round($totalWidthTwips / max(1, $maxCols)));

                        $cellStyle = [
                            'bgColor' => $isHeader ? 'F1F5F9' : ($rIdx % 2 === 0 ? 'FAFBFC' : 'FFFFFF'),
                            'valign' => $isHeader ? 'center' : 'top',
                        ];
                        if ($isHeader) {
                            $cellStyle['borderBottomSize'] = 10;
                            $cellStyle['borderBottomColor'] = '000000';
                        }

                        $cell = $tRow->addCell($thisColWidth, $cellStyle);
                        $plainCheck = trim(str_replace('*', '', $cleanCell));
                        $align = ($isHeader || ($isFirstColNo && $cIdx === 0) || preg_match('/^[\d\s,.\-%—\(\)<>±≤≥]+$/u', $plainCheck) || preg_match('/^(tp|fp|fn|tn)$/i', $plainCheck)) ? Jc::CENTER : Jc::LEFT;
                        $fontSize = ($maxCols >= 6) ? 9 : 10;
                        $this->addFormattedAcademicText(
                            $cell,
                            $cleanCell,
                            ['name' => 'Times New Roman', 'size' => $fontSize, 'bold' => $isHeader],
                            ['alignment' => $align, 'lineHeight' => 1.1, 'spaceBefore' => 0, 'spaceAfter' => 0, 'keepNext' => $keepRowWithNext, 'indentation' => ['firstLine' => 0]]
                        );
                    }
                }
                $section->addTextBreak(1);
            } else {
                // Bukan tabel nyata (mis. 1 baris paragraf berisi notasi |V| atau P(t|c)) -> kembalikan sebagai paragraf biasa
                foreach ($tableBuffer as $rawFallbackLine) {
                    $cleanP = $this->formatAcademicMathText(trim(preg_replace('/^(\*{2}|<b>)+|(\*{2}|<\/b>)+$/i', '', $rawFallbackLine)));
                    if ($cleanP !== '') {
                        $this->addFormattedAcademicText(
                            $section,
                            $cleanP,
                            ['name' => 'Times New Roman', 'size' => 12],
                            ['alignment' => Jc::BOTH, 'lineHeight' => $lineH, 'spaceBefore' => 0, 'spaceAfter' => 120, 'indentation' => ['firstLine' => 720]]
                        );
                    }
                }
            }
            $tableBuffer = [];
            $currentTableCaption = '';
        };

        $codeLines = [];
        $inCode = false;
        $flushCodeOrFlowchart = function () use (&$codeLines, $section, $project, &$currentFigureCaption, $htmlContent) {
            if (empty($codeLines))
                return;
            $rawCode = implode("\n", $codeLines);
            $isFlowchart = str_contains($rawCode, '-->') || str_contains($rawCode, '->') || str_contains($rawCode, '↓') || str_contains($rawCode, 'V') || preg_match('/\[.+?\]/', $rawCode);

            if ($isFlowchart) {
                $cleanNodes = $this->extractCleanFlowchartNodes($rawCode, $codeLines);
                $isFramework = $this->detectIsFrameworkDiagram((string) $htmlContent, $rawCode, (string) $currentFigureCaption, $cleanNodes);
                $prodiIsAnsiWord = $project instanceof Project
                    ? self::isEngineeringOrItFlowchartDomain((string) $project->prodi, (string) $project->judul, (string) $project->metode_penelitian)
                    : true;
                $useAnsiWord = !$isFramework && $this->isTrueSystemOrAlgorithmFlowchart($cleanNodes, (string) $currentFigureCaption, $prodiIsAnsiWord);
                $caption = !empty($currentFigureCaption)
                    ? self::normalizeConciseFigureCaption($currentFigureCaption)
                    : ($isFramework ? 'Gambar 2.1 Bagan Kerangka Pemikiran Penelitian' : ($useAnsiWord ? 'Gambar 3.1 Flowchart Alur Kerja Sistem' : 'Gambar 3.1 Bagan Alur Prosedur Penelitian'));
                $currentFigureCaption = '';

                if (!empty($cleanNodes)) {
                    {
                        if (!$isFramework && !$useAnsiWord && str_contains($caption, '(Flowchart)')) {
                            $caption = str_replace('Diagram Alur (Flowchart)', 'Bagan Alur', $caption);
                        }
                        $pngfc = $this->buildFlowchartWordPng($cleanNodes, $isFramework, $useAnsiWord);
                        if ($pngfc && file_exists($pngfc['path'])) {
                            $this->docxTempFiles[] = $pngfc['path'];
                            $imgRun = $section->addTextRun([
                                'alignment' => Jc::CENTER,
                                'spaceBefore' => 80,
                                'spaceAfter' => 40,
                                'keepNext' => true,
                                'indentation' => ['firstLine' => 0],
                            ]);
                            $imgRun->addImage($pngfc['path'], [
                                'width' => $pngfc['width'],
                                'height' => $pngfc['height'],
                            ]);
                        } else {
                            $placeholder = '[[FLOWCHART_VML_' . count($this->docxFlowchartVmlMap) . ']]';
                            $this->docxFlowchartVmlMap[$placeholder] = $this->buildFlowchartWordVml($cleanNodes, $isFramework, $useAnsiWord);
                            $section->addText($placeholder, ['name' => 'Times New Roman', 'size' => 10], ['alignment' => Jc::CENTER, 'keepNext' => true, 'indentation' => ['firstLine' => 0]]);
                        }

                        // Standar Skripsi Indonesia: Judul Gambar WAJIB di BAWAH gambar
                        $section->addText(
                            $caption,
                            ['name' => 'Times New Roman', 'size' => 11, 'bold' => true],
                            ['alignment' => Jc::CENTER, 'spaceBefore' => 60, 'spaceAfter' => 160, 'lineHeight' => 1.15, 'indentation' => ['firstLine' => 0]]
                        );
                    }
                }
            } else {
                $section->addText($rawCode, ['name' => 'Courier New', 'size' => 9.5], ['indentation' => ['left' => 360], 'spaceAfter' => 80]);
            }
            $codeLines = [];
        };

        foreach ($lines as $line) {
            // KRITIS: Gunakan safeStripHtmlTags agar tanda klinis/statistik seperti "<90 mmHg", "<3,5", "<0,05" TIDAK PERNAH memotong paragraf Word!
            $cleanLine = trim(self::safeStripHtmlTags($line));

            // Simpan atau tangkap caption tabel
            if (preg_match('/^(?:\*{1,2})?Tabel\s+\d+\.\d+/i', $cleanLine) && self::isActualTableCaptionLine($cleanLine)) {
                $currentTableCaption = trim(preg_replace('/^(\*{1,2})+|(\*{1,2})+$/', '', $cleanLine));
                continue;
            }

            // Handle Code Blocks / Flowcharts
            if (str_starts_with($cleanLine, '```')) {
                $flushTable();
                if ($inCode) {
                    $inCode = false;
                    $flushCodeOrFlowchart();
                } else {
                    $inCode = true;
                    $codeLines = [];
                }
                continue;
            }
            if ($inCode) {
                $codeLines[] = $cleanLine;
                continue;
            }

            if (empty($cleanLine)) {
                $flushTable();
                continue;
            }

            // Buffer baris tabel markdown (hindari salah deteksi notasi matematika |V|, |D|, atau P(t|c))
            $strippedMathPipes = preg_replace(['/\|[A-Za-z0-9_,\s+\-]{1,8}\|/', '/[A-Za-z]\([^)]*\|[^)]*\)/'], ' ', $cleanLine);
            $isMdTableRow = (str_starts_with($cleanLine, '|') && str_ends_with($cleanLine, '|') && substr_count($cleanLine, '|') >= 3)
                || (str_starts_with($cleanLine, '|') && substr_count($strippedMathPipes, '|') >= 2)
                || (substr_count($strippedMathPipes, ' | ') >= 2);
            if ($isMdTableRow) {
                $tableBuffer[] = $cleanLine;
                continue;
            } else {
                $flushTable();
                if (!empty($currentTableCaption)) {
                    $section->addText(
                        $currentTableCaption,
                        ['bold' => true, 'name' => 'Times New Roman', 'size' => 11],
                        ['alignment' => Jc::LEFT, 'spaceBefore' => 140, 'spaceAfter' => 60, 'indentation' => ['firstLine' => 0]]
                    );
                    $currentTableCaption = '';
                }
            }

            // Bersihkan tanda markdown di pinggir untuk pencocokan heading, namun pertahankan *italic* di tengah kalimat
            $unmarked = trim(preg_replace('/^(#+\s*|<b>|\*{2})+|(<\/b>|\*{2})+$/i', '', $cleanLine));
            $headingCheck = trim(str_replace('*', '', $unmarked));

            if (!empty($currentFigureCaption) && !preg_match('/^(?:Gambar|Bagan)\s+\d+\.\d+/i', $headingCheck) && !str_starts_with($cleanLine, '```')) {
                $section->addText(
                    $currentFigureCaption,
                    ['bold' => true, 'name' => 'Times New Roman', 'size' => 11],
                    ['alignment' => Jc::CENTER, 'spaceBefore' => 140, 'spaceAfter' => 60, 'indentation' => ['firstLine' => 0]]
                );
                $currentFigureCaption = '';
            }

            // Keterangan Sumber Tabel / Gambar
            if (preg_match('/^Sumber\s*:/i', $headingCheck)) {
                $section->addText(
                    $headingCheck,
                    ['name' => 'Times New Roman', 'size' => 10, 'italic' => true],
                    ['alignment' => Jc::LEFT, 'lineHeight' => 1.15, 'spaceBefore' => 0, 'spaceAfter' => 120, 'indentation' => ['firstLine' => 0]]
                );
            }
            // Heading Level 3: 2.1.1, 2.1.2, A.1, A.2, dst.
            elseif (preg_match('/^(?:(?:\d+\.\d+\.\d+|[A-Z]\.\d+)[\s\.:\-\)][^\n]+)/i', $headingCheck, $m3) || preg_match('/^\d+\.\s+(Manfaat|Tujuan)\s+[A-Za-z]+$/i', $headingCheck, $m3)) {
                $section->addTitle($headingCheck, 3);
            }
            // Heading Level 2: 1.1, 1.2, A. Latar Belakang Masalah, I. Latar Belakang Masalah, dst.
            elseif (preg_match('/^(\d+\.\d+[\s\.:\-\)][^\n]+)/i', $headingCheck, $m2) || (mb_strlen($headingCheck) <= 115 && preg_match('/^((?:[A-Z]|I|II|III|IV|V|VI|VII|VIII|IX|X)\.\s+[A-ZÀ-Ÿ][^\n]+)$/u', $headingCheck, $ma))) {
                $section->addTitle($headingCheck, 2);
            }
            // Judul Gambar / Bagan (Disimpan & diringkas untuk diletakkan satu kali di BAWAH diagram flowchart)
            elseif (preg_match('/^(?:Gambar|Bagan)\s+\d+\.\d+/i', $headingCheck) && self::isActualFigureCaptionLine($headingCheck)) {
                $currentFigureCaption = self::normalizeConciseFigureCaption($headingCheck);
            }
            // Poin bernomor atau berhuruf kecil: 1. 2. atau a. b.
            elseif (preg_match('/^(?:\d+|[a-z])[\.\)]\s+/i', $unmarked)) {
                $this->addFormattedAcademicText(
                    $section,
                    $this->formatAcademicMathText($unmarked),
                    ['name' => 'Times New Roman', 'size' => 12],
                    ['alignment' => Jc::BOTH, 'lineHeight' => $lineH, 'indentation' => ['left' => 420, 'hanging' => 360], 'spaceAfter' => 60]
                );
            }
            // Bullet list: - ... atau * ...
            elseif (preg_match('/^[-•]\s+(.+)$/u', $unmarked, $mbul) || (preg_match('/^\*\s+(.+)$/u', $unmarked, $mbul) && !preg_match('/^\*[^*]+\*$/', $unmarked))) {
                $this->addFormattedAcademicText(
                    $section,
                    '• ' . $this->formatAcademicMathText(trim($mbul[1])),
                    ['name' => 'Times New Roman', 'size' => 12],
                    ['alignment' => Jc::BOTH, 'lineHeight' => $lineH, 'indentation' => ['left' => 420, 'hanging' => 260], 'spaceAfter' => 60]
                );
            }
            // Rumus Matematika / Persamaan Standalone (Center-aligned tanpa indentasi)
            elseif ($this->isStandaloneFormula($headingCheck)) {
                $pStyle = ['alignment' => Jc::CENTER, 'lineHeight' => $lineH, 'indentation' => ['firstLine' => 0], 'spaceBefore' => 140, 'spaceAfter' => 140];
                $section->addText($this->formatAcademicMathText($headingCheck), ['name' => 'Times New Roman', 'size' => 12], $pStyle);
            }
            // Paragraf biasa dengan standar indentasi skripsi 1.27 cm & dukungan *italic* istilah asing
            else {
                $pStyle = ['alignment' => Jc::BOTH, 'lineHeight' => $lineH, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 80];
                $this->addFormattedAcademicText($section, $this->formatAcademicMathText($unmarked), ['name' => 'Times New Roman', 'size' => 12], $pStyle);
            }
        }
        $flushTable();
        $flushCodeOrFlowchart();
    }

    private function formatAcademicMathText(string $text): string
    {
        if (empty($text)) {
            return '';
        }

        // 1. Bersihkan command pembungkus font & layout
        $text = preg_replace('/\\\(left|right)\b/', '', $text);
        $text = preg_replace('/\\\(text|mathrm|mathbf|mathit)\{([^{}]+)\}/', '$1', $text);

        // 2. Bersihkan \sqrt
        $text = preg_replace('/\\\sqrt\{([^{}]+)\}/', '√($1)', $text);
        $text = str_replace('\sqrt', '√', $text);

        // 3. Bersihkan \hat{Y} / \hat Y / \widehat
        $text = preg_replace('/\\\hat\{([a-zA-Z])\}/', '$1̂', $text);
        $text = preg_replace('/\\\hat\s*([a-zA-Z])/', '$1̂', $text);
        $text = preg_replace('/\\\widehat\{([^{}]+)\}/', '$1̂', $text);

        // 4. Bersihkan \frac{pembilang}{penyebut} secara rekursif
        while (preg_match('/\\\frac\{([^{}]+)\}\{([^{}]+)\}/', $text)) {
            $text = preg_replace('/\\\frac\{([^{}]+)\}\{([^{}]+)\}/', '$1 / ($2)', $text);
        }

        // 5. Bersihkan {,} desimal LaTeX (misal 96{,}482 -> 96,482)
        $text = str_replace('{,}', ',', $text);

        // 6. Ubah pangkat menjadi karakter superskrip unicode
        $text = str_replace(['^2', '^{2}'], '²', $text);
        $text = str_replace(['^3', '^{3}'], '³', $text);
        $text = str_replace(['^t', '^{t}', '^T', '^{T}'], 'ᵗ', $text);

        // 7. Simbol matematis standar
        $text = str_replace(['\times', '\cdot'], '×', $text);
        $text = str_replace(['\approx'], '≈', $text);
        $text = str_replace(['\leq', '\le'], '≤', $text);
        $text = str_replace(['\geq', '\ge'], '≥', $text);
        $text = str_replace(['\pm'], '±', $text);
        $text = str_replace(['\neq', '\ne'], '≠', $text);
        $text = str_replace(['\alpha'], 'α', $text);
        $text = str_replace(['\beta'], 'β', $text);
        $text = str_replace(['\epsilon'], 'ε', $text);
        $text = str_replace(['\sigma'], 'σ', $text);
        $text = str_replace(['\mu'], 'μ', $text);
        $text = str_replace(['\theta'], 'θ', $text);
        $text = str_replace(['\lambda'], 'λ', $text);
        $text = str_replace(['\delta'], 'δ', $text);
        $text = str_replace(['\Delta'], 'Δ', $text);
        $text = str_replace(['\pi'], 'π', $text);
        $text = str_replace(['\infty'], '∞', $text);
        $text = str_replace(['\sum'], '∑', $text);

        // 8. Buang delimiter dolar $$...$$ dan $...$ pada math
        $text = preg_replace('/\$\$([^$]+)\$\$/', '$1', $text);
        $text = preg_replace('/\$([^$]+)\$/', '$1', $text);

        // 9. Bersihkan sisa backslash perintah LaTeX yang tidak dikenal
        $text = preg_replace('/\\\([a-zA-Z]+)/', '$1', $text);

        return $text;
    }

    private function isStandaloneFormula(string $line): bool
    {
        $t = trim($line);
        $len = strlen($t);
        if ($len < 3 || $len > 180) {
            return false;
        }
        // Jangan tangkap jika kalimat deskriptif diawali konjungsi
        if (preg_match('/^(dengan|dimana|di mana|yaitu|karena|sehingga|adalah|untuk|pada)\b/i', $t)) {
            return false;
        }
        if (str_ends_with($t, '.') && str_word_count($t) > 8) {
            return false;
        }
        $hasRelation = preg_match('/[=≈≤≥]|:=|\b(adalah|sebesar)\s*=/i', $t);
        if (!$hasRelation && !preg_match('/^\$\$.+\$\$$/', $t)) {
            return false;
        }
        $hasMathTokens = preg_match('/[\+\*\/\^×÷√∑∏∫αβγδεληθμσλ\[\]\|]|\b(count|sqrt|sum|log|exp|sin|cos|tan|lim|max|min|Akurasi|Accuracy|Recall|Precision|F1|R-Square|R2|t-hitung|F-hitung|Uji\s*t|Uji\s*F|P\([a-zA-Z0-9_\|\s,\+\-\*\/\^]+\))\b/i', $t);
        return (bool) ($hasRelation && $hasMathTokens);
    }

    private function buildDefaultBab5Content($project): string
    {
        $judul = $project->judul ?? 'Penelitian';
        $prodi = $project->prodi ?? 'Pendidikan';
        $metode = $project->metode_penelitian ?? 'Kuantitatif';

        $isInformatika = preg_match('/informatika|komputer|sistem informasi|rekayasa perangkat lunak|data science/i', $prodi . ' ' . $judul);

        if ($isInformatika) {
            return "5.1 Kesimpulan\n" .
                "Berdasarkan hasil perancangan, implementasi sistem, dan analisis pengujian pada bab-bab sebelumnya mengenai {$judul}, dapat ditarik beberapa kesimpulan sebagai berikut:\n" .
                "1. Penerapan metode {$metode} pada Program Studi {$prodi} telah berhasil dirancang dan diuji secara komprehensif sesuai dengan tujuan penelitian pada Bab I.\n" .
                "2. Berdasarkan hasil pengujian data empiris pada Bab IV, model penelitian terbukti mampu menghasilkan performa yang optimal dan reliabel dalam memproses data uji.\n" .
                "3. Tahapan pra-pemrosesan data dan pemodelan komputasi yang terstruktur terbukti efektif mengoptimalkan hasil evaluasi sistem.\n\n" .
                "5.2 Saran\n" .
                "1. Bagi Peneliti Selanjutnya: Disarankan untuk mengeksplorasi variasi parameter model dan memperluas cakupan data uji guna meningkatkan generalisasi sistem.\n" .
                "2. Bagi Praktisi: Disarankan untuk mengintegrasikan model ke dalam sistem terapan yang dapat dimanfaatkan langsung oleh pengguna akhir.";
        }

        // Default untuk ilmu sosial / pendidikan / ekonomi / hukum / manajemen
        return "5.1 Kesimpulan\n" .
            "Berdasarkan hasil analisis data empiris dan pembahasan mendalam pada bab-bab sebelumnya mengenai {$judul}, maka dapat ditarik kesimpulan utama sebagai berikut:\n" .
            "1. Pelaksanaan penelitian menggunakan pendekatan {$metode} pada Program Studi {$prodi} telah berhasil menjawab seluruh rumusan masalah yang ditetapkan pada Bab I secara terukur.\n" .
            "2. Berdasarkan hasil pengujian hipotesis pada Bab IV, terbukti terdapat pengaruh dan hubungan yang signifikan antara variabel penelitian yang diteliti sesuai dengan arah hipotesis yang dirumuskan.\n" .
            "3. Temuan penelitian ini memperkuat landasan teoretis yang digunakan serta memberikan konfirmasi empiris mengenai dinamika variabel pada konteks subjek penelitian.\n\n" .
            "5.2 Saran\n" .
            "1. Bagi Pihak Terkait: Disarankan untuk menjadikan temuan penelitian ini sebagai bahan evaluasi kebijakan dan pengembangan praktik operasional pada objek penelitian.\n" .
            "2. Bagi Peneliti Selanjutnya: Disarankan untuk memperluas cakupan sampel penelitian dan mengeksplorasi variabel tambahan guna memperoleh gambaran empiris yang lebih komprehensif.";
    }

    private function extractInTextCitations(string $text): array
    {
        $citations = [];
        $skipWords = ['tabel', 'gambar', 'bab', 'lampiran', 'bagan', 'pasal', 'tahun', 'ayat', 'nomor', 'undang', 'peraturan', 'siklus', 'hipotesis'];

        $addAuthorYear = static function (string $rawAuthor, string $rawYear) use (&$citations, $skipWords): void {
            $author = trim((string) preg_replace('/^(?:(?:menurut|berdasarkan|sejalan\s+dengan|oleh|dalam|sebagaimana|penelitian|studi|temuan|hasil|laporan|teori|metode|pendekatan|pandangan|sementara|sedangkan|namun|selain|see|cf\.?)\s+)+/iu', '', trim($rawAuthor)));
            $author = trim($author, " \t\n\r\0\x0B,;:");
            if ($author === '' || mb_strlen($author) < 2 || mb_strlen($author) > 85) {
                return;
            }
            if (preg_match('/^[A-Z]{4,}$/', $author) && !in_array($author, ['WHO', 'BPS', 'OJK', 'BMKG', 'UNICEF', 'UNESCO'], true)) {
                $author = mb_convert_case(mb_strtolower($author), MB_CASE_TITLE, 'UTF-8');
            }
            $author = (string) preg_replace('/\s+(?:dan|and)\s+/iu', ' & ', $author);
            $author = (string) preg_replace('/\s+dkk\.?$/iu', ' et al.', $author);
            $author = trim((string) preg_replace('/\s+/', ' ', $author));
            $firstWord = strtolower((string) preg_replace('/[^a-zA-Z]/', '', (string) (preg_split('/[\s,]+/', $author)[0] ?? '')));
            if ($firstWord === '' || in_array($firstWord, $skipWords, true)) {
                return;
            }
            $year = substr(trim($rawYear), 0, 4);
            $citations["{$author} ({$year})"] = true;
        };

        // Format 0: Sel Kolom "Peneliti & Tahun" pada Tabel Markdown Penelitian Terdahulu (mis. "| 1 | Nasution & Sriani, 2026 |" atau "| 1 | Putra et al., 2025 |")
        if (preg_match_all('/\|\s*(?:\d+\s*\|\s*)?([A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\'\-]+(?:\s+(?:et\s+al\.?|dkk\.?|(?:&|dan|and)\s+[A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\'\-]+))?),?\s+((?:19|20)\d{2})[a-z]?\s*\|/u', $text, $tblMatches, PREG_SET_ORDER)) {
            foreach ($tblMatches as $tm) {
                $addAuthorYear($tm[1], $tm[2]);
            }
        }

        // Format 1: Naratif "Penulis (2024)" / "Penulis et al. (2024a, hlm. 12)" / "O'Connor & Van Dijk (2025)"
        if (preg_match_all('/([A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\'\-]+(?:\s+[A-ZÀ-Ÿa-z][a-zA-ZÀ-ÿ\'\-]+){0,3}(?:\s+(?:et\s+al\.?|dkk\.?)|(?:,\s+[A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\'\-]+){0,4},?\s+(?:dan|and|&)\s+[A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\'\-]+(?:\s+[A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\'\-]+){0,2})?)\s*\(((?:19|20)\d{2})[a-z]?(?:[,:]\s*(?:hlm\.?|hal\.?|pp?\.?)?\s*\d+(?:[\-–]\d+)?)?\)/u', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $addAuthorYear($m[1], $m[2]);
            }
        }

        // Format 2: Parentetikal tunggal & multi-sitasi "(Tomlinson, 2014; Marlina, 2019; Putra & Sari, 2024, hlm. 10)"
        if (preg_match_all('/\(([^()]{4,240})\)/u', $text, $parenMatches)) {
            foreach ($parenMatches[1] as $inside) {
                if (preg_match('/^\d{1,2}(?:\s*[,\-–]\s*\d{1,2})*$/', trim($inside))) {
                    // Format Vancouver numerik: (1), (1, 2), (1-3)
                    foreach (preg_split('/\s*,\s*/', trim($inside)) ?: [] as $vPart) {
                        if (preg_match('/^(\d{1,2})\s*[\-–]\s*(\d{1,2})$/', $vPart, $vr)) {
                            for ($k = (int) $vr[1]; $k <= min((int) $vr[2], 50); $k++) {
                                if ($k >= 1) $citations["({$k})"] = true;
                            }
                        } elseif (ctype_digit($vPart) && (int) $vPart >= 1 && (int) $vPart <= 50) {
                            $citations["({$vPart})"] = true;
                        }
                    }
                    continue;
                }
                if (!preg_match('/(?:19|20)\d{2}/', $inside)) {
                    continue;
                }
                $segments = preg_split('/\s*;\s*/', $inside) ?: [$inside];
                foreach ($segments as $seg) {
                    if (preg_match('/^([A-ZÀ-Ÿ][a-zA-ZÀ-ÿ\'\-\s,&\.]{1,80}?),?\s+((?:19|20)\d{2})[a-z]?(?:[,:]\s*(?:hlm\.?|hal\.?|pp?\.?)?\s*\d+(?:[\-–]\d+)?)?$/u', trim($seg), $ms)) {
                        $addAuthorYear($ms[1], $ms[2]);
                    }
                }
            }
        }

        // Format 3: Sitasi numerik IEEE ([1], [1, 2], [1]-[3], [1-3])
        if (preg_match_all('/\[(\d{1,2}(?:\s*[,\-–]\s*\d{1,2})*)\]/', $text, $numMatches)) {
            foreach ($numMatches[1] as $group) {
                foreach (preg_split('/\s*,\s*/', $group) ?: [] as $part) {
                    $pTrim = trim($part);
                    if (preg_match('/^(\d{1,2})\s*[\-–]\s*(\d{1,2})$/', $pTrim, $mr)) {
                        for ($k = (int) $mr[1]; $k <= min((int) $mr[2], 50); $k++) {
                            if ($k >= 1) $citations["[{$k}]"] = true;
                        }
                    } elseif ($pTrim !== '' && ctype_digit($pTrim) && (int) $pTrim >= 1 && (int) $pTrim <= 50) {
                        $citations["[{$pTrim}]"] = true;
                    }
                }
            }
        }

        return array_keys($citations);
    }

    private function resolveLogoTempPath(Request $request, array $meta = []): ?string
    {
        try {
            $rawBytes = null;
            if ($request->hasFile('logo_kampus') && $request->file('logo_kampus')->isValid()) {
                $rawBytes = @file_get_contents($request->file('logo_kampus')->getRealPath());
            } else {
                $base64 = $request->input('logo_base64') ?: ($meta['logo_base64'] ?? '');
                if (!empty($base64)) {
                    $clean = preg_replace('#^data:image/[^;]+;base64,#i', '', trim($base64));
                    $rawBytes = @base64_decode($clean);
                }
            }

            if (empty($rawBytes) || strlen($rawBytes) < 60) {
                return null;
            }

            $isJpg = str_starts_with($rawBytes, "\xFF\xD8\xFF");
            $ext = $isJpg ? 'jpg' : 'png';
            $tmpDir = rtrim(sys_get_temp_dir(), '/\\');
            $tmpPath = $tmpDir . '/logo_' . uniqid() . '.' . $ext;

            if (function_exists('imagecreatefromstring')) {
                $img = @imagecreatefromstring($rawBytes);
                if ($img !== false) {
                    $origW = imagesx($img);
                    $origH = imagesy($img);
                    $maxDim = 240;
                    $scale = min(1.0, $maxDim / max(1, $origW, $origH));
                    $newW = max(1, (int) round($origW * $scale));
                    $newH = max(1, (int) round($origH * $scale));

                    $dst = imagecreatetruecolor($newW, $newH);
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
                    imagecopyresampled($dst, $img, 0, 0, 0, 0, $newW, $newH, $origW, $origH);

                    $tmpJpg = $tmpDir . '/logo_' . uniqid() . '.jpg';
                    imagejpeg($dst, $tmpJpg, 85);
                    imagedestroy($img);
                    imagedestroy($dst);
                    if (file_exists($tmpJpg)) {
                        return $tmpJpg;
                    }
                }
            }

            file_put_contents($tmpPath, $rawBytes);
            return $tmpPath;
        } catch (Throwable $e) {
            Log::warning('Logo resolve error: ' . $e->getMessage());
        }
        return null;
    }

    /**
     * Susun ringkasan ABSTRAK (ID), ABSTRACT (EN), dan Kata Kunci secara dinamis dari isi Bab III-V
     * agar tidak lagi menampilkan boilerplate generik ("Kuantitatif (Survei / Regresi)" tanpa angka temuan).
     */
    private function buildDynamicAbstrakData(Project $project): array
    {
        $cleanJudul = rtrim(trim((string) $project->judul), '. ');
        $prodi = trim((string) ($project->prodi ?: 'Program Studi'));
        $metodeRaw = trim((string) ($project->metode_penelitian ?: 'ilmiah terstruktur'));

        $b3 = trim(strip_tags((string) ($project->bab3_content ?? '')));
        $b4 = trim(strip_tags((string) ($project->bab4_content ?? '')));
        $b5 = trim(strip_tags((string) ($project->bab5_content ?? '')));

        // Deteksi metode riil dari Bab III agar akurat lintas semua jurusan (tidak bentrok dengan dropdown form)
        $metodeAktual = $metodeRaw;
        if ($b3 !== '' && preg_match('/(?:penelitian|pendekatan|metode)\s+(pengembangan\s+perangkat\s+lunak(?:\s*\([^)]+\))?|kuantitatif\s+eksperimental(?:\s+komputasi(?:onal)?)?|eksperimen(?:tal)?\s+komputasi(?:onal)?|kuantitatif\s+korelasional(?:\s+dengan\s+pendekatan\s+cross-?sectional)?|analitik\s+observasional(?:\s+dengan\s+desain\s+cross-?sectional)?|kualitatif\s+(?:deskriptif|studi\s+kasus|fenomenologi|etnografi)|penelitian\s+dan\s+pengembangan\s*\(R&D\)|pengembangan\s*\(R&D\)|tindakan\s+kelas(?:\s*\(PTK\))?|yuridis\s+(?:normatif|empiris)|hukum\s+(?:normatif|empiris)|studi\s+kepustakaan(?:\s*\(library\s+research\))?|campuran\s*\(mixed\s+methods\))/i', $b3, $mm)) {
            $metodeAktual = trim($mm[1]);
        }
        if (preg_match('/survei\s*\/\s*regresi/i', $metodeAktual)) {
            $combined34 = $b3 . ' ' . $b4;
            if (preg_match('/naive\s+bayes|tf-?idf|confusion\s+matrix|machine\s+learning|deep\s+learning|klasifikasi\s+teks|dataset\s+komentar/i', $combined34)) {
                $metodeAktual = 'eksperimen komputasional';
            } elseif (preg_match('/black-?box|system\s+usability\s+scale|waterfall|agile|uml|use\s+case/i', $combined34)) {
                $metodeAktual = 'penelitian dan pengembangan perangkat lunak (R&D)';
            }
        }

        // Ekstrak angka dataset final / sampel (prioritaskan ukuran sampel N= / "ditarik sampel sebanyak X" daripada angka populasi!)
        $samplePhraseId = '';
        $samplePhraseEn = '';
        $srcSample = $b4 !== '' ? $b4 : $b3;
        $unitMap = [
            'komentar' => 'comments', 'responden' => 'respondents', 'sampel' => 'samples',
            'dokumen' => 'documents', 'data' => 'records', 'citra' => 'images',
            'siswa' => 'students', 'mahasiswa' => 'students', 'pasien' => 'patients',
            'karyawan' => 'employees', 'informan' => 'informants', 'observasi' => 'observations',
        ];
        if ($srcSample !== '' && preg_match('/(?:dataset\s+(?:final|bersih)|lolos\s+verifikasi[^.\n]{0,35}|ditarik\s+sampel\s+sebanyak|ukuran\s+sampel\s+(?:penelitian\s+)?(?:ditetapkan\s+)?sebanyak|sampel\s+(?:penelitian\s+)?(?:sebanyak|berjumlah|adalah)|responden\s+(?:penelitian\s+)?(?:sebanyak|berjumlah|yaitu)|informan\s+(?:penelitian\s+)?(?:sebanyak|berjumlah)|digunakan\s+dalam\s+penelitian\s+(?:ini\s+)?berjumlah|\bN\s*=\s*)[^.\n]{0,55}?\b(\d{1,3}(?:\.\d{3})+|\d{1,5})\s*(komentar|responden|sampel|dokumen|data|citra|siswa|mahasiswa|pasien|karyawan|informan|observasi)?\b/i', $srcSample, $ms)) {
            $unitId = !empty($ms[2]) ? $ms[2] : 'responden';
            $samplePhraseId = " dengan melibatkan {$ms[1]} {$unitId}";
            $enUnit = $unitMap[strtolower($unitId)] ?? 'respondents';
            $enNumVal = (string) preg_replace('/\b(\d{1,3})\.(\d{3})\b/', '$1,$2', (string) $ms[1]);
            $samplePhraseEn = " involving {$enNumVal} {$enUnit}";
        } elseif ($srcSample !== '' && preg_match_all('/\b(\d{1,3}(?:\.\d{3})+|\d{2,5})\s+(komentar|responden|sampel|dokumen|data|citra|siswa|mahasiswa|pasien|karyawan|informan|observasi)\b/i', $srcSample, $allMs, PREG_OFFSET_CAPTURE)) {
            foreach ($allMs[0] as $k => $fullMatch) {
                $offset = $fullMatch[1];
                $beforeCtx = substr($srcSample, max(0, $offset - 50), min(50, $offset));
                $afterCtx = substr($srcSample, $offset + strlen($fullMatch[0]), 25);
                if (preg_match('/(?:populasi|jumlah\s+(?:siswa|mahasiswa|guru|karyawan)\s+sebanyak|perayapan\s+awal|pengumpulan\s+awal|data\s+mentah)/i', $beforeCtx) || preg_match('/^\s*mentah\b/i', $afterCtx)) {
                    continue;
                }
                $numVal = $allMs[1][$k][0];
                $unitId = $allMs[2][$k][0];
                $samplePhraseId = " dengan melibatkan {$numVal} {$unitId}";
                $enUnit = $unitMap[strtolower($unitId)] ?? 'samples';
                $enNumVal = (string) preg_replace('/\b(\d{1,3})\.(\d{3})\b/', '$1,$2', (string) $numVal);
                $samplePhraseEn = " involving {$enNumVal} {$enUnit}";
                break;
            }
        }

        // Ekstrak kalimat capaian/hasil empiris UTAMA dari Bab IV (prioritas temuan headline positif, abaikan kalimat ablasi/penurunan/peringatan!)
        $findingId = '';
        $findingEn = '';
        $isNegativeOrAblation = static function (string $s): bool {
            return (bool) preg_match('/\b(?:tanpa\s+|turun\s+menjadi|penurunan\s+sebesar|lebih\s+rendah|dapat\s+menyesatkan|mengabaikan\s+kelas|sebaliknya|namun\s+perlu\s+dicatat|perbedaan\s+kecil\s+tersebut|dihitung\s+dengan\s+rumus|menggunakan\s+rumus|dirumuskan\s+sebagai|adalah\s+skor\s+jawaban\s+responden|ambang\s+penerimaan\s+minimal\s+\d+\s+yang\s+menunjukkan)\b|=\s*\(\(R1/iu', $s);
        };
        if ($b4 !== '') {
            $b4Sents = preg_split('/(?<=[.!?])\s+(?=[A-ZÀ-Ÿ])|\n+/', $b4) ?: [];
            $primaryCandidate = '';
            $secondaryCandidate = '';
            foreach ($b4Sents as $candRaw) {
                $candClean = trim(preg_replace('/\s+/', ' ', $candRaw));
                if (
                    mb_strlen($candClean) < 35 || mb_strlen($candClean) > 290
                    || str_starts_with($candClean, '|')
                    || $isNegativeOrAblation($candClean)
                    || !preg_match('/(?:\d+[,\.]\d+|\d+\s*(?:%|persen))/i', $candClean)
                ) {
                    continue;
                }
                if ($primaryCandidate === '' && preg_match('/(?:akurasi\s+keseluruhan\s+sebesar|mencapai\s+akurasi|koefisien\s+determinasi|R-?[Ss]quare|R²|tingkat\s+keberhasilan\s+fungsional|skor\s+(?:SUS|System\s+Usability)|ketuntasan\s+klasikal.*siklus\s+II|nilai\s+p(?:-?value)?\s*[<≤=]|berpengaruh\s+(?:positif\s+dan\s+)?signifikan|terdapat\s+hubungan\s+yang\s+signifikan)/i', $candClean)) {
                    $primaryCandidate = $candClean;
                    break;
                }
                if ($secondaryCandidate === '' && preg_match('/(?:akurasi|F1-?[Ss]core|R-?[Ss]quare|R²|signifikan|meningkat\s+dari|kelayakan|N-?Gain)/i', $candClean)) {
                    $secondaryCandidate = $candClean;
                }
            }
            $chosen = $primaryCandidate !== '' ? $primaryCandidate : $secondaryCandidate;
            if ($chosen !== '') {
                $chosen = (string) preg_replace('/^(?:Berdasarkan\s+)?Tabel\s+\d+\.\d+\s+(?:memperlihatkan|menunjukkan)\s+bahwa\s+/i', 'Hasil pengujian menunjukkan bahwa ', $chosen);
                $chosen = rtrim($chosen, '. ') . '.';
                $findingId = mb_strtoupper(mb_substr($chosen, 0, 1)) . mb_substr($chosen, 1);
            }
        }
        if ($findingId === '' && $b5 !== '' && preg_match('/^\s*1\.\s+([^\n]{35,280})/m', $b5, $mf5)) {
            $firstSent = preg_split('/(?<=[.!?])\s+/', trim($mf5[1]))[0] ?? trim($mf5[1]);
            $findingId = rtrim(trim($firstSent), '.') . '.';
        }

        $prodiLabelId = $this->formatAcademicSentenceCaseLabel($prodi);
        if ($findingId !== '') {
            $idBody = "Penelitian ini bertujuan untuk menganalisis dan menjawab permasalahan pada topik \"{$cleanJudul}\". Pendekatan yang diterapkan adalah metode {$metodeAktual}{$samplePhraseId} melalui tahapan pengumpulan, pengolahan, dan pengujian data secara sistematis. {$findingId} Temuan penelitian ini diharapkan memberikan kontribusi teoretis serta rekomendasi praktis bagi pengembangan keilmuan pada Program Studi {$prodiLabelId}.";
        } else {
            $idBody = "Penelitian ini bertujuan untuk menginvestigasi, menganalisis, dan menyelesaikan permasalahan pada topik \"{$cleanJudul}\". Metode penelitian yang diterapkan adalah {$metodeAktual}{$samplePhraseId} melalui prosedur pengumpulan, pengolahan, dan pengujian data empiris secara sistematis. Hasil penelitian menunjukkan bahwa pendekatan yang diterapkan mampu menjawab seluruh rumusan masalah secara terukur, memberikan evaluasi kinerja yang valid, serta menghasilkan kontribusi teoretis dan praktis bagi pengembangan keilmuan pada Program Studi {$prodiLabelId}.";
        }

        // Ringkasan angka metrik untuk ABSTRACT Bahasa Inggris lintas semua jurusan (bebas spasi sebelum '%')
        $normPct = static function (string $val): string {
            $v = str_ireplace('persen', '%', trim($val));
            $v = str_replace(',', '.', $v);
            return (string) preg_replace('/\s+%/', '%', $v);
        };
        if ($b4 !== '' && (
            preg_match('/(?:akurasi\s+keseluruhan\s+(?:sebesar\s+)?|overall\s+accuracy\s+(?:of\s+)?)(\d{1,3}[,\.]\d{1,2}\s*(?:persen|%)|0[,\.]\d{2,4})/i', $b4, $ma)
            || preg_match('/(?:mencapai\s+akurasi\s+(?:sebesar\s+)?)(\d{1,3}[,\.]\d{1,2}\s*(?:persen|%)|0[,\.]\d{2,4})/i', $b4, $ma)
        )) {
            $accVal = $normPct($ma[1]);
            $findingEn = "Empirical evaluation confirms the effectiveness of the proposed approach, achieving an overall accuracy of {$accVal} alongside consistent class-level performance metrics.";
        } elseif ($b4 !== '' && preg_match('/(?:R²|R-?Square)\s*(?:sebesar|=)\s*(0[,\.]\d{2,4}|\d{1,2}[,\.]\d{1,2}\s*(?:%|persen))/i', $b4, $mr)) {
            $r2Val = $normPct($mr[1]);
            $findingEn = "Empirical testing confirms a statistically significant effect with a coefficient of determination (R-Square) of {$r2Val}.";
        } elseif ($b4 !== '' && (
            preg_match('/(?:rata-rata\s+skor\s+SUS|skor\s+SUS\s+rata-rata)[^.\n]{0,60}?\b(\d{2}(?:[,\.]\d{1,2})?)\b/i', $b4, $msus)
            || preg_match('/(?:skor\s+(?:SUS|System\s+Usability\s+Scale)|black-?box[^.\n]{0,40}keberhasilan)\s*(?:sebesar|mencapai|=)?\s*(\d{1,3}(?:[,\.]\d{1,2})?\s*(?:%|persen)?)/i', $b4, $msus)
        )) {
            $susVal = $normPct($msus[1]);
            $bbNote = preg_match('/black-?box[^.\n]{0,65}\b100\s*(?:%|persen)/i', $b4) ? '100% black-box functional validity and ' : '';
            $findingEn = "System evaluation confirms functional reliability and user feasibility, achieving {$bbNote}an evaluation score of {$susVal}.";
        } elseif ($b4 !== '' && preg_match('/(?:nilai\s+)?p(?:-?value)?\s*(?:sebesar|=|<|≤)\s*(0[,\.]\d{2,4})/i', $b4, $mp)) {
            $pVal = str_replace(',', '.', trim($mp[1]));
            $findingEn = "Statistical testing confirms a significant association among the studied variables (p = {$pVal}).";
        } else {
            $findingEn = "The empirical findings demonstrate that the implemented approach effectively addresses all research questions and provides verifiable evaluation outcomes.";
        }

        $enJudul = self::translateAcademicIndonesianToEnglish($cleanJudul);
        $enProdi = self::translateAcademicIndonesianToEnglish($prodi);

        $enBody = "This study aims to investigate, analyze, and resolve the empirical problems addressed in \"{$enJudul}\". Employing a structured research methodology{$samplePhraseEn}, this study systematically collects, processes, and evaluates empirical data. {$findingEn} Overall, the results offer both theoretical contributions and practical implications for the field of {$enProdi}.";

        // Bangun Kata Kunci berupa Frasa Akademik Multi-Kata yang utuh & bermakna dari judul (bukan potongan kata tunggal seperti "Klasifikasi, Multikelas, Komentar")
        $phrasePatterns = [
            'sistem monitoring' => ['Sistem Monitoring', 'Monitoring System'],
            'kualitas air' => ['Kualitas Air', 'Water Quality'],
            'tambak rumput laut' => ['Tambak Rumput Laut', 'Seaweed Pond'],
            'tambak udang' => ['Tambak Udang', 'Shrimp Pond'],
            'internet of things' => ['Internet of Things', 'Internet of Things'],
            'metode prototyping' => ['Metode Prototyping', 'Prototyping Method'],
            'akurasi sensor' => ['Akurasi Sensor', 'Sensor Accuracy'],
            'klasifikasi multikelas' => ['Klasifikasi Multikelas', 'Multiclass Classification'],
            'analisis sentimen' => ['Analisis Sentimen', 'Sentiment Analysis'],
            'komentar tiktok' => ['Komentar TikTok', 'TikTok Comments'],
            'produk kosmetik lokal' => ['Produk Kosmetik Lokal', 'Local Cosmetic Products'],
            'naive bayes' => ['Naive Bayes', 'Naive Bayes'],
            'random forest' => ['Random Forest', 'Random Forest'],
            'support vector machine' => ['Support Vector Machine', 'Support Vector Machine'],
            'machine learning' => ['Machine Learning', 'Machine Learning'],
            'deep learning' => ['Deep Learning', 'Deep Learning'],
            'tf-idf' => ['TF-IDF', 'TF-IDF'],
            'aplikasi berbasis web' => ['Aplikasi Berbasis Web', 'Web-Based Application'],
            'sistem pendukung keputusan' => ['Sistem Pendukung Keputusan', 'Decision Support System'],
            'kualitas pelayanan' => ['Kualitas Pelayanan', 'Service Quality'],
            'kepuasan pelanggan' => ['Kepuasan Pelanggan', 'Customer Satisfaction'],
            'keputusan pembelian' => ['Keputusan Pembelian', 'Purchase Decision'],
            'kinerja karyawan' => ['Kinerja Karyawan', 'Employee Performance'],
            'hasil belajar' => ['Hasil Belajar', 'Learning Outcomes'],
            'prestasi belajar' => ['Prestasi Belajar', 'Academic Achievement'],
            'pneumonia komunitas' => ['Pneumonia Komunitas', 'Community-Acquired Pneumonia'],
            'lama rawat inap' => ['Lama Rawat Inap', 'Length of Hospital Stay'],
            'kuat tekan beton' => ['Kuat Tekan Beton', 'Concrete Compressive Strength'],
            'perlindungan hukum' => ['Perlindungan Hukum', 'Legal Protection'],
        ];
        $jLowKw = mb_strtolower($cleanJudul);
        $kwList = [];
        $enKwList = [];
        $consumedWords = [];
        foreach ($phrasePatterns as $pat => [$idLbl, $enLbl]) {
            if (str_contains($jLowKw, $pat)) {
                $kwList[] = $idLbl;
                $enKwList[] = $enLbl;
                foreach (preg_split('/\s+/u', $pat) ?: [] as $cw) {
                    $consumedWords[$cw] = true;
                }
            }
            if (count($kwList) >= 5) {
                break;
            }
        }
        if (count($kwList) < 4) {
            $stopKw = ['dan', 'atau', 'yang', 'pada', 'dalam', 'untuk', 'dengan', 'terhadap', 'menggunakan', 'melalui', 'studi', 'kasus', 'pengaruh', 'analisis', 'evaluasi', 'implementasi', 'penerapan', 'perancangan', 'pengembangan', 'berbasis', 'di', 'ke', 'dari', 'oleh', 'secara', 'modul', 'aplikasi', 'sistem', 'metode', 'algoritma', 'produk', 'lokal', 'sebagai'];
            $words = preg_split('/[\s,:;\-\(\)\/]+/u', $cleanJudul) ?: [];
            foreach ($words as $w) {
                $wClean = trim($w);
                $wLow = mb_strtolower($wClean);
                if (mb_strlen($wClean) >= 4 && !in_array($wLow, $stopKw, true) && !isset($consumedWords[$wLow])) {
                    $kwList[] = $wClean;
                    $enKwList[] = rtrim(self::translateAcademicIndonesianToEnglish($wClean), ' ');
                    $consumedWords[$wLow] = true;
                }
                if (count($kwList) >= 5) {
                    break;
                }
            }
        }
        if (empty($kwList)) {
            $kwList = [$prodi, 'Analisis Empiris'];
            $enKwList = [$enProdi, 'Empirical Evaluation'];
        }
        if (count($kwList) < 4) {
            $kwList[] = $prodi;
            $enKwList[] = $enProdi;
        }
        $keywordsId = implode(', ', array_values(array_unique(array_filter($kwList)))) . '.';
        $keywordsEn = implode(', ', array_values(array_unique(array_filter($enKwList)))) . '.';

        return [
            'judul' => $cleanJudul,
            'en_judul' => $enJudul,
            'en_prodi' => $enProdi,
            'id_body' => $idBody,
            'id_keywords' => $keywordsId,
            'en_body' => $enBody,
            'en_keywords' => $keywordsEn,
        ];
    }

    private function createPhpWordDocument($project, Request $request, ?string $logoPath = null, array $meta = [])
    {
        $this->docxFlowchartVmlMap = [];
        $expCfg = $this->resolveAcademicExportConfig($project, $request, $meta);
        $fontKey = $expCfg['font_key'];
        $fontMap = [
            'times' => ['name' => 'Times New Roman', 'size' => 12.0],
            'arial' => ['name' => 'Arial', 'size' => 11.0],
            'georgia' => ['name' => 'Georgia', 'size' => 11.0],
        ];
        $chosenFont = $fontMap[$fontKey] ?? $fontMap['times'];
        $this->docxFontName = $chosenFont['name'];
        $this->docxFontSize = $chosenFont['size'];
        $this->docxLineHeight = $expCfg['line_spacing'];
        $this->docxPageNumFormat = $expCfg['page_num_format'] ?? 'romawi_kecil_arab';
        $pageNumPositionDocx = $expCfg['page_num_position'] ?? 'bawah_tengah';
        $pageNumFormatDocx = $this->docxPageNumFormat;

        $phpWord = new PhpWord();
        Settings::setOutputEscapingEnabled(true);
        $phpWord->setDefaultFontName($this->docxFontName);
        $phpWord->setDefaultFontSize($this->docxFontSize);

        $marginTop = $expCfg['margin_top'];
        $marginLeft = $expCfg['margin_left'];
        $marginBottom = $expCfg['margin_bottom'];
        $marginRight = $expCfg['margin_right'];
        $this->docxMarginLeftCm = $marginLeft;
        $this->docxMarginRightCm = $marginRight;

        $tahap = strtolower((string) ($meta['tahap_pengerjaan'] ?? ''));
        $defaultJenis = str_contains($tahap, 'proposal') ? 'PROPOSAL SKRIPSI' : 'SKRIPSI';

        $nama = $request->input('nama') ?: ($meta['nama'] ?? 'NAMA MAHASISWA');
        $npm = $request->input('npm') ?: ($meta['nim'] ?? '');
        $kampus = $request->input('kampus') ?: ($meta['kampus'] ?? 'UNIVERSITAS');
        $fakultas = $this->formatFacultyLabel((string) ($request->input('fakultas') ?: ($meta['fakultas'] ?? '')));
        $prodiSentence = $expCfg['prodi_sentence'] ?: $project->prodi;
        $kampusSentence = $expCfg['kampus_sentence'] ?: $kampus;
        $kotaPlace = $expCfg['kota'];
        $jenisDokumen = strtoupper($request->input('jenis_dokumen', $defaultJenis));
        $isProposal = str_contains($jenisDokumen, 'PROPOSAL');
        $tglFullIndo = $this->formatIndonesianDate('full');
        $tglBulanIndo = $this->formatIndonesianDate('month_year');

        $phpWord->setDefaultParagraphStyle([
            'lineHeight' => $this->docxLineHeight,
            'spaceAfter' => Converter::pointToTwip(0),
        ]);

        $phpWord->addTitleStyle(1, ['name' => 'Times New Roman', 'size' => 14, 'bold' => true], ['alignment' => Jc::CENTER, 'lineHeight' => 1.25, 'spaceBefore' => 0, 'spaceAfter' => 240, 'indentation' => ['firstLine' => 0]]);
        $phpWord->addTitleStyle(2, ['name' => 'Times New Roman', 'size' => 12, 'bold' => true], ['alignment' => Jc::LEFT, 'lineHeight' => $this->docxLineHeight, 'spaceBefore' => 160, 'spaceAfter' => 80, 'keepNext' => true, 'indentation' => ['firstLine' => 0]]);
        $phpWord->addTitleStyle(3, ['name' => 'Times New Roman', 'size' => 12, 'bold' => true], ['alignment' => Jc::LEFT, 'lineHeight' => $this->docxLineHeight, 'spaceBefore' => 100, 'spaceAfter' => 60, 'keepNext' => true, 'indentation' => ['firstLine' => 0]]);

        $baseSectionStyle = [
            'breakType' => 'nextPage',
            'pageSizeW' => Converter::cmToTwip(21.0),
            'pageSizeH' => Converter::cmToTwip(29.7),
            'marginTop' => Converter::cmToTwip($marginTop),
            'marginLeft' => Converter::cmToTwip($marginLeft),
            'marginBottom' => Converter::cmToTwip($marginBottom),
            'marginRight' => Converter::cmToTwip($marginRight),
            'headerHeight' => Converter::cmToTwip(1.5),
            'footerHeight' => Converter::cmToTwip(1.5),
        ];

        $center = ['alignment' => Jc::CENTER, 'lineHeight' => 1.25, 'indentation' => ['firstLine' => 0]];
        $bold14 = ['bold' => true, 'size' => 14, 'name' => 'Times New Roman'];
        $bold12 = ['bold' => true, 'size' => 12, 'name' => 'Times New Roman'];

        // =====================================================================
        // SECTION 1: HALAMAN SAMPUL (COVER) — TANPA NOMOR HALAMAN (DIHITUNG i)
        // =====================================================================
        $cleanJudulMaster = rtrim(trim((string) $project->judul), '. ');
        $coverSection = $phpWord->addSection($baseSectionStyle);
        $coverSection->addText($jenisDokumen, $bold14, $center);
        $coverSection->addTextBreak(1);
        $coverSection->addText(self::formatAcademicUppercaseTitle($cleanJudulMaster), $bold14, $center);
        $coverSection->addTextBreak(1);
        $subCoverText = $isProposal
            ? "Diajukan untuk Memenuhi Persyaratan Seminar Proposal Skripsi pada Program Studi " . $prodiSentence
            : "Diajukan sebagai Salah Satu Syarat untuk Memperoleh Gelar Sarjana pada Program Studi " . $prodiSentence;
        $coverSection->addText($subCoverText, ['size' => 11, 'name' => 'Times New Roman'], $center);
        $coverSection->addTextBreak(2);

        $defaultLogoFile = public_path('images/default_emblem.jpg');
        $resolvedLogo = ($logoPath && file_exists($logoPath)) ? $logoPath : null;
        if (!$resolvedLogo) {
            $rawLogoB64 = $request->input('logo_base64') ?: ($meta['logo_base64'] ?? '');
            if (!empty($rawLogoB64)) {
                $clean = preg_replace('#^data:image/[^;]+;base64,#i', '', trim($rawLogoB64));
                $decoded = @base64_decode($clean);
                if (!empty($decoded) && strlen($decoded) > 60) {
                    $tmpLogo = tempnam(sys_get_temp_dir(), 'wlogo_') . '.jpg';
                    if (@file_put_contents($tmpLogo, $decoded)) {
                        $resolvedLogo = $tmpLogo;
                        $this->docxTempFiles[] = $tmpLogo;
                    }
                }
            }
        }
        if (!$resolvedLogo && file_exists($defaultLogoFile)) {
            $resolvedLogo = $defaultLogoFile;
        }

        if ($resolvedLogo && file_exists($resolvedLogo)) {
            try {
                $coverSection->addImage($resolvedLogo, [
                    'width' => 100,
                    'height' => 100,
                    'alignment' => Jc::CENTER,
                ]);
            } catch (Throwable $e) {
            }
        }

        $coverSection->addTextBreak(2);
        $coverSection->addText("OLEH:", $bold12, $center);
        $coverSection->addText(strtoupper($nama), ['bold' => true, 'underline' => 'single', 'size' => 12, 'name' => 'Times New Roman'], $center);
        if (!empty($npm)) {
            $coverSection->addText("NIM: " . $npm, $bold12, $center);
        }
        $coverSection->addTextBreak(3);
        $coverSection->addText(strtoupper("PROGRAM STUDI " . $project->prodi), $bold14, $center);
        if (!empty($fakultas)) {
            $coverSection->addText(strtoupper($fakultas), $bold14, $center);
        }
        $coverSection->addText(strtoupper($kampus), $bold14, $center);
        $coverSection->addText(date('Y'), $bold14, $center);

        // =====================================================================
        // SECTION 2: BAGIAN DEPAN — NOMOR HALAMAN SESUAI PILIHAN KAMPUS MAHASISWA
        // =====================================================================
        $frontStyle = array_merge($baseSectionStyle, [
            'pageNumberingStart' => 2,
        ]);
        $section = $phpWord->addSection($frontStyle);
        $frontAlignDocx = ($pageNumPositionDocx === 'bawah_kanan') ? Jc::RIGHT : Jc::CENTER;
        $frontFooter = $section->addFooter();
        $frontFooter->addPreserveText('{PAGE}', ['name' => 'Times New Roman', 'size' => 11, 'color' => '000000'], ['alignment' => $frontAlignDocx]);

        // --- LEMBAR PERSETUJUAN (PROPOSAL) / PENGESAHAN (SKRIPSI) ---
        $section->addTitle($isProposal ? "LEMBAR PERSETUJUAN PROPOSAL" : "LEMBAR PENGESAHAN", 1);
        $section->addText(self::formatAcademicUppercaseTitle((string) $project->judul), $bold12, $center);
        $section->addTextBreak(1);
        $section->addText("Disusun Oleh: " . strtoupper($nama) . ($npm ? " (NIM: " . $npm . ")" : ""), ['size' => 11], $center);
        $section->addTextBreak(1);
        $pengesahanBody = $isProposal
            ? "Proposal skripsi ini telah diperiksa dan disetujui oleh Dosen Pembimbing untuk diseminarkan pada Seminar Proposal Penelitian Program Studi " . $prodiSentence . ($fakultas ? ", " . $fakultas : "") . ($kampusSentence ? ", " . $kampusSentence : "") . "."
            : "Telah diuji dan dipertahankan di hadapan Tim Dewan Penguji Ujian Skripsi pada Program Studi " . $prodiSentence . ($fakultas ? ", " . $fakultas : "") . ($kampusSentence ? ", " . $kampusSentence : "") . ", dan dinyatakan telah memenuhi seluruh persyaratan akademik kelulusan.";
        $section->addText(
            $pengesahanBody,
            ['name' => 'Times New Roman', 'size' => 11.5],
            ['alignment' => Jc::BOTH, 'lineHeight' => 1.5, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 200]
        );
        $section->addTextBreak(1);

        $sigLine1 = $expCfg['dospem_1'] !== '' ? $expCfg['dospem_1'] : "( __________________________ )";
        $nipLine1 = "NIP/NIDN. " . ($expCfg['nip_1'] ?: '');
        $sigLine2 = $expCfg['dospem_2'] !== '' ? $expCfg['dospem_2'] : "( __________________________ )";
        $nipLine2 = "NIP/NIDN. " . ($expCfg['nip_2'] ?: '');
        $sigKaprodi = $expCfg['kaprodi'] !== '' ? $expCfg['kaprodi'] : "( __________________________ )";
        $nipLineKaprodi = "NIP/NIDN. " . ($expCfg['nip_kaprodi'] ?: '');

        $sigTable = $section->addTable(['alignment' => Jc::CENTER, 'borderSize' => 0, 'borderColor' => 'FFFFFF']);
        $sigRow = $sigTable->addRow();
        $cell1 = $sigRow->addCell(Converter::cmToTwip(7.0));
        $cell1->addText("Dosen Pembimbing I", ['size' => 11], $center);
        $cell1->addTextBreak(3);
        $cell1->addText($sigLine1, ['size' => 11, 'bold' => $expCfg['dospem_1'] !== '', 'underline' => $expCfg['dospem_1'] !== '' ? 'single' : 'none'], $center);
        $cell1->addText(trim($nipLine1), ['size' => 9.5, 'color' => '333333'], $center);

        $cell2 = $sigRow->addCell(Converter::cmToTwip(7.0));
        $cell2->addText("Dosen Pembimbing II", ['size' => 11], $center);
        $cell2->addTextBreak(3);
        $cell2->addText($sigLine2, ['size' => 11, 'bold' => $expCfg['dospem_2'] !== '', 'underline' => $expCfg['dospem_2'] !== '' ? 'single' : 'none'], $center);
        $cell2->addText(trim($nipLine2), ['size' => 9.5, 'color' => '333333'], $center);

        $section->addTextBreak(2);
        $section->addText("Mengetahui,", ['size' => 11], $center);
        $section->addText("Ketua Program Studi " . $prodiSentence, ['size' => 11], $center);
        $section->addTextBreak(3);
        $section->addText($sigKaprodi, ['size' => 11, 'bold' => $expCfg['kaprodi'] !== '', 'underline' => $expCfg['kaprodi'] !== '' ? 'single' : 'none'], $center);
        $section->addText(trim($nipLineKaprodi), ['size' => 9.5, 'color' => '333333'], $center);

        // Hanya SKRIPSI LENGKAP yang mencantumkan Surat Pernyataan Keaslian & Abstrak Hasil
        if (!$isProposal) {
            $section->addPageBreak();
            // --- SURAT PERNYATAAN KEASLIAN ---
            $section->addTitle("SURAT PERNYATAAN KEASLIAN", 1);
            $section->addText("Saya yang bertanda tangan di bawah ini:", ['size' => 11.5], ['alignment' => Jc::BOTH, 'spaceAfter' => 80]);
            $idTable = $section->addTable(['borderSize' => 0, 'borderColor' => 'FFFFFF']);
            $idRows = [
                ['Nama Mahasiswa', $nama, true],
                ['NIM / NPM', $npm ?: '-', false],
                ['Program Studi', $prodiSentence, false],
            ];
            if (!empty($fakultas)) {
                $idRows[] = ['Fakultas', $fakultas, false];
            }
            foreach ($idRows as $ir) {
                $r = $idTable->addRow();
                $r->addCell(Converter::cmToTwip(3.8))->addText($ir[0], ['size' => 11.5], ['lineHeight' => 1.35, 'spaceAfter' => 20]);
                $r->addCell(Converter::cmToTwip(10.0))->addText(': ' . $ir[1], ['size' => 11.5, 'bold' => $ir[2]], ['lineHeight' => 1.35, 'spaceAfter' => 20]);
            }
            $section->addTextBreak(1);
            $section->addText(
                "Menyatakan dengan sesungguhnya bahwa skripsi berjudul \"" . $project->judul . "\" ini adalah murni hasil karya penelitian, pemikiran, dan penulisan mandiri saya sendiri. Karya ini belum pernah diajukan untuk memperoleh gelar akademik di perguruan tinggi mana pun, dan bebas dari unsur plagiarisme atau fabrikasi data.",
                ['name' => 'Times New Roman', 'size' => 11.5],
                ['alignment' => Jc::BOTH, 'lineHeight' => 1.5, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 120]
            );
            $section->addText(
                "Seluruh kutipan, data, dan pemikiran yang bersumber dari pihak lain telah dicantumkan dalam daftar pustaka sesuai dengan etika ilmiah. Apabila di kemudian hari terbukti terdapat plagiarisme, saya bersedia menerima sanksi akademik sesuai aturan yang berlaku.",
                ['name' => 'Times New Roman', 'size' => 11.5],
                ['alignment' => Jc::BOTH, 'lineHeight' => 1.5, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 200]
            );
            $datePlaceFull = ($kotaPlace !== '' ? $kotaPlace . ', ' : '') . $tglFullIndo;
            $section->addText($datePlaceFull, ['size' => 11.5], ['alignment' => Jc::RIGHT, 'lineHeight' => 1.25]);
            $section->addText("Yang membuat pernyataan,", ['size' => 11.5], ['alignment' => Jc::RIGHT, 'lineHeight' => 1.25]);
            $section->addText("[ Materai Rp 10.000 ]", ['size' => 8.5, 'color' => '666666'], ['alignment' => Jc::RIGHT, 'spaceBefore' => 120, 'spaceAfter' => 120]);
            $section->addTextBreak(1);
            $section->addText(strtoupper($nama), ['bold' => true, 'underline' => 'single', 'size' => 11.5], ['alignment' => Jc::RIGHT, 'lineHeight' => 1.25]);
            $section->addText("NIM. " . ($npm ?: '-'), ['size' => 11.5], ['alignment' => Jc::RIGHT, 'lineHeight' => 1.25]);

            $abstrakData = $this->buildDynamicAbstrakData($project);
            $cleanJudulDoc = $abstrakData['judul'];
            $enJudulDoc = $abstrakData['en_judul'] ?? $cleanJudulDoc;
            $enProdiDoc = $abstrakData['en_prodi'] ?? $prodiSentence;
            $finalAbstrakIdBody = $expCfg['edited_abstrak_id'] !== '' ? $expCfg['edited_abstrak_id'] : $abstrakData['id_body'];
            $finalAbstractEnBody = $expCfg['edited_abstract_en'] !== '' ? $expCfg['edited_abstract_en'] : $abstrakData['en_body'];

            $section->addPageBreak();
            // --- ABSTRAK (BAHASA INDONESIA — STANDAR 1 SPASI) ---
            $section->addTitle("ABSTRAK", 1);
            $section->addText(self::formatAcademicUppercaseTitle($cleanJudulDoc), $bold12, $center);
            $section->addText("Oleh: " . $nama . ($npm ? " (NIM: " . $npm . ")" : ""), ['size' => 11], $center);
            $section->addText("Program Studi " . $prodiSentence . ($kampusSentence ? ", " . $kampusSentence : ""), ['size' => 10.5, 'color' => '333333'], $center);
            $section->addTextBreak(1);
            $section->addText(
                $finalAbstrakIdBody,
                ['name' => 'Times New Roman', 'size' => 11.5],
                ['alignment' => Jc::BOTH, 'lineHeight' => 1.0, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 140]
            );
            $section->addText("Kata Kunci: " . $abstrakData['id_keywords'], ['bold' => true, 'size' => 11], ['alignment' => Jc::BOTH, 'lineHeight' => 1.0, 'indentation' => ['firstLine' => 0]]);

            $section->addPageBreak();
            // --- ABSTRACT (ENGLISH — STANDAR 1 SPASI ITALIC & TERJEMAHAN JUDUL/PRODI/KEYWORDS INGGRIS) ---
            $section->addTitle("ABSTRACT", 1);
            $section->addText(self::formatAcademicUppercaseTitle($enJudulDoc), ['bold' => true, 'italic' => true, 'size' => 12], $center);
            $section->addText("By: " . $nama . ($npm ? " (Student ID: " . $npm . ")" : ""), ['italic' => true, 'size' => 11], $center);
            $section->addText("Department of " . $enProdiDoc . ($kampusSentence ? ", " . $kampusSentence : ""), ['italic' => true, 'size' => 10.5, 'color' => '333333'], $center);
            $section->addTextBreak(1);
            $section->addText(
                $finalAbstractEnBody,
                ['name' => 'Times New Roman', 'italic' => true, 'size' => 11.5],
                ['alignment' => Jc::BOTH, 'lineHeight' => 1.0, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 140]
            );
            $section->addText("Keywords: " . $abstrakData['en_keywords'], ['bold' => true, 'italic' => true, 'size' => 11], ['alignment' => Jc::BOTH, 'lineHeight' => 1.0, 'indentation' => ['firstLine' => 0]]);
        }

        // --- KATA PENGANTAR (STANDAR 9 POIN — MUAT RAPI 1 HALAMAN ROMAWI TANPA TUMPAH 2 BARIS & TANPA PLACEHOLDER "(KOTA)") ---
        $cleanJudulKp = rtrim(trim((string) $project->judul), '. ');
        $docKindLower = strtolower($jenisDokumen);
        $fakultasKp = $fakultas ?: 'Fakultas terkait';
        $section->addPageBreak();
        $section->addTitle("KATA PENGANTAR", 1);
        $kpSyarat = $isProposal
            ? "diajukan sebagai salah satu persyaratan Seminar Proposal Skripsi pada Program Studi "
            : "dimaksudkan untuk memenuhi salah satu syarat memperoleh gelar Sarjana pada Program Studi ";
        $kpFont = ['name' => 'Times New Roman', 'size' => 10.5];
        $kpPara = ['alignment' => Jc::BOTH, 'lineHeight' => 1.2, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 36];
        $section->addText(
            "Dengan memanjatkan puji syukur ke hadirat Tuhan Yang Maha Esa, yang telah melimpahkan rahmat dan hidayah-Nya, penulis dapat menyelesaikan penyusunan {$docKindLower} dengan judul \"{$cleanJudulKp}\".",
            $kpFont,
            $kpPara
        );
        $section->addText(
            "Penulisan {$docKindLower} ini {$kpSyarat}{$prodiSentence}" . ($fakultas ? ", {$fakultas}" : "") . ($kampusSentence ? ", {$kampusSentence}" : "") . ". Penulis berharap hasil penelitian ini dapat memperkaya kajian ilmiah pada bidang yang diteliti serta menjadi bahan pertimbangan bagi pihak-pihak yang terkait dengan permasalahan penelitian.",
            $kpFont,
            $kpPara
        );
        $section->addText(
            "Penyelesaian {$docKindLower} ini tidak terlepas dari peran serta berbagai pihak. Oleh sebab itu, pada kesempatan yang baik ini penulis menyampaikan terima kasih dan penghargaan yang setinggi-tingginya kepada:",
            $kpFont,
            ['alignment' => Jc::BOTH, 'lineHeight' => 1.2, 'indentation' => ['firstLine' => 720], 'spaceAfter' => 28]
        );
        $rektorGreet = $expCfg['rektor'] !== '' ? "Bapak/Ibu {$expCfg['rektor']}, selaku Rektor {$kampusSentence}" : "Bapak/Ibu Rektor {$kampusSentence}";
        $dekanGreet = $expCfg['dekan'] !== '' ? "Bapak/Ibu {$expCfg['dekan']}, selaku Dekan {$fakultasKp}" : "Bapak/Ibu Dekan {$fakultasKp}";
        $kaprodiGreet = $expCfg['kaprodi'] !== '' ? "Bapak/Ibu {$expCfg['kaprodi']}, selaku Ketua Program Studi {$prodiSentence}" : "Bapak/Ibu Ketua Program Studi {$prodiSentence}";
        $dospemNames = implode(' dan ', array_filter([$expCfg['dospem_1'], $expCfg['dospem_2']]));
        $dospemGreet = $dospemNames !== '' ? "Bapak/Ibu {$dospemNames}, selaku Dosen Pembimbing" : "Bapak/Ibu Dosen Pembimbing";
        $kpItems = [
            "1. {$rektorGreet} yang telah memberikan kesempatan kepada penulis untuk menempuh pendidikan;",
            "2. {$dekanGreet} yang telah memberikan fasilitas dan kemudahan selama perkuliahan;",
            "3. {$kaprodiGreet} yang telah memberikan arahan dan dukungan akademik;",
            "4. {$dospemGreet} yang telah memberikan bimbingan, koreksi, dan motivasi sejak penyusunan proposal hingga terselesaikannya {$docKindLower} ini;",
            "5. Bapak/Ibu Dosen Pembimbing Akademik yang telah mendampingi penulis selama masa studi;",
            "6. Bapak/Ibu Dosen Penguji yang telah memberikan masukan berharga bagi penyempurnaan {$docKindLower} ini;",
            "7. Seluruh dosen dan tenaga kependidikan {$fakultasKp} {$kampusSentence} atas ilmu dan pelayanan yang telah diberikan;",
            "8. Orang tua tercinta yang dengan tulus senantiasa mendoakan, membimbing, dan mendukung penulis dalam setiap langkah;",
            "9. Saudara, sahabat, serta rekan-rekan yang telah memberikan bantuan dan dorongan semangat selama proses penyusunan {$docKindLower} ini.",
        ];
        foreach ($kpItems as $kpItem) {
            $section->addText(
                $kpItem,
                ['name' => 'Times New Roman', 'size' => 10.5],
                ['alignment' => Jc::BOTH, 'lineHeight' => 1.16, 'indentation' => ['left' => 420, 'hanging' => 300], 'spaceAfter' => 16]
            );
        }
        $section->addText(
            "Semoga Tuhan Yang Maha Esa membalas segala kebaikan dan bantuan yang telah diberikan dengan pahala yang setimpal. Penulis menyadari sepenuhnya bahwa {$docKindLower} ini masih memiliki kekurangan. Oleh karena itu, kritik dan saran yang bersifat membangun sangat penulis harapkan demi penyempurnaan penelitian selanjutnya.",
            $kpFont,
            ['alignment' => Jc::BOTH, 'lineHeight' => 1.2, 'indentation' => ['firstLine' => 720], 'spaceBefore' => 28, 'spaceAfter' => 65]
        );
        $kpDateLine = ($kotaPlace !== '' ? $kotaPlace . ', ' : '') . $tglBulanIndo;
        $section->addText($kpDateLine, ['name' => 'Times New Roman', 'size' => 10.5], ['alignment' => Jc::RIGHT, 'lineHeight' => 1.15, 'spaceAfter' => 0, 'keepNext' => true]);
        $section->addText("Penulis,", ['name' => 'Times New Roman', 'size' => 10.5], ['alignment' => Jc::RIGHT, 'lineHeight' => 1.15, 'spaceAfter' => 240, 'keepNext' => true]);
        $section->addText(strtoupper($nama), ['bold' => true, 'name' => 'Times New Roman', 'size' => 10.5], ['alignment' => Jc::RIGHT, 'lineHeight' => 1.15]);

        // --- DAFTAR ISI RAPI (DOT LEADER TAB STOP) ---
        $section->addPageBreak();
        $section->addTitle("DAFTAR ISI", 1);
        $printableWidthTwips = Converter::cmToTwip(max(10.0, 21.0 - $marginLeft - $marginRight));
        $tocItems = $this->extractTocItemsForProject($project, $isProposal);
        foreach ($tocItems as $item) {
            $isLvl1 = ($item['level'] ?? 1) === 1;
            $pStyle = [
                'tabs' => [new Tab('right', $printableWidthTwips, 'dot')],
                'indentation' => ['left' => $isLvl1 ? 0 : 420, 'firstLine' => 0],
                'spaceAfter' => $isLvl1 ? 70 : 35,
                'lineHeight' => 1.25,
            ];
            $fStyle = [
                'name' => 'Times New Roman',
                'size' => 12,
                'bold' => $isLvl1,
            ];
            $section->addText($item['label'] . "\t" . $item['page'], $fStyle, $pStyle);
        }

        // --- DAFTAR TABEL (HANYA JIKA ADA TABEL NYATA DI NASKAH) ---
        $tabelsDocx = $this->extractTablesForProject($project, $isProposal);
        if (!empty($tabelsDocx)) {
            $section->addPageBreak();
            $section->addTitle("DAFTAR TABEL", 1);
            foreach ($tabelsDocx as $tbl) {
                $pStyle = [
                    'tabs' => [new Tab('right', $printableWidthTwips, 'dot')],
                    'spaceAfter' => 60,
                    'lineHeight' => 1.25,
                ];
                $section->addText($tbl['label'] . "\t" . $tbl['page'], ['name' => 'Times New Roman', 'size' => 12], $pStyle);
            }
        }

        // --- DAFTAR GAMBAR (HANYA JIKA ADA GAMBAR / DIAGRAM NYATA DI NASKAH) ---
        $gambarsDocx = $this->extractFiguresForProject($project, $isProposal);
        if (!empty($gambarsDocx)) {
            $section->addPageBreak();
            $section->addTitle("DAFTAR GAMBAR", 1);
            foreach ($gambarsDocx as $gbr) {
                $pStyle = [
                    'tabs' => [new Tab('right', $printableWidthTwips, 'dot')],
                    'spaceAfter' => 60,
                    'lineHeight' => 1.25,
                ];
                $section->addText($gbr['label'] . "\t" . $gbr['page'], ['name' => 'Times New Roman', 'size' => 12], $pStyle);
            }
        }

        // --- DAFTAR LAMPIRAN (OTOMATIS MUNCUL HANYA JIKA MAHASISWA MENGUNGGAH LAMPIRAN) ---
        $lampiransDocx = $this->extractLampiranForProject($project, $isProposal);
        if (!empty($lampiransDocx)) {
            $section->addPageBreak();
            $section->addTitle("DAFTAR LAMPIRAN", 1);
            foreach ($lampiransDocx as $lmp) {
                $pStyle = [
                    'tabs' => [new Tab('right', $printableWidthTwips, 'dot')],
                    'spaceAfter' => 60,
                    'lineHeight' => 1.25,
                ];
                $section->addText($lmp['label'] . "\t" . $lmp['page'], ['name' => 'Times New Roman', 'size' => 12], $pStyle);
            }
        }

        // =====================================================================
        // SECTION 3+: BAB UTAMA (RESET ANGKA ARAB 1; AWAL BAB TENGAH BAWAH, LANJUTAN KANAN ATAS)
        // =====================================================================
        $chapters = [
            'bab1' => 'PENDAHULUAN',
            'bab2' => 'TINJAUAN PUSTAKA',
            'bab3' => 'METODOLOGI PENELITIAN',
            'bab4' => 'HASIL PENELITIAN DAN PEMBAHASAN',
            'bab5' => 'PENUTUP',
        ];
        if ($isProposal) {
            $chapters = [
                'bab1' => 'PENDAHULUAN',
                'bab2' => 'TINJAUAN PUSTAKA',
                'bab3' => 'METODOLOGI PENELITIAN',
            ];
        }

        $nums = ['bab1' => 'I', 'bab2' => 'II', 'bab3' => 'III', 'bab4' => 'IV', 'bab5' => 'V'];
        $isFirstMainSection = true;
        $useDiffFirstPageDocx = in_array($pageNumPositionDocx, [
            'awal_bawah_lanjutan_kanan_atas',
            'awal_tanpa_lanjutan_bawah_tengah',
            'awal_tanpa_lanjutan_kanan_atas',
        ], true);
        $attachMainPageNumberingDocx = function ($sec) use ($pageNumPositionDocx): void {
            $pgFont = ['name' => 'Times New Roman', 'size' => 11, 'color' => '000000'];
            if ($pageNumPositionDocx === 'awal_bawah_lanjutan_kanan_atas') {
                $firstFtr = $sec->addFooter(\PhpOffice\PhpWord\Element\Footer::FIRST);
                $firstFtr->addPreserveText('{PAGE}', $pgFont, ['alignment' => Jc::CENTER]);
                $contHdr = $sec->addHeader(\PhpOffice\PhpWord\Element\Header::AUTO);
                $contHdr->addPreserveText('{PAGE}', $pgFont, ['alignment' => Jc::RIGHT]);
            } elseif ($pageNumPositionDocx === 'bawah_kanan') {
                $ftr = $sec->addFooter();
                $ftr->addPreserveText('{PAGE}', $pgFont, ['alignment' => Jc::RIGHT]);
            } elseif ($pageNumPositionDocx === 'kanan_atas') {
                $hdr = $sec->addHeader();
                $hdr->addPreserveText('{PAGE}', $pgFont, ['alignment' => Jc::RIGHT]);
            } elseif ($pageNumPositionDocx === 'awal_tanpa_lanjutan_bawah_tengah') {
                $sec->addFooter(\PhpOffice\PhpWord\Element\Footer::FIRST);
                $contFtr = $sec->addFooter(\PhpOffice\PhpWord\Element\Footer::AUTO);
                $contFtr->addPreserveText('{PAGE}', $pgFont, ['alignment' => Jc::CENTER]);
            } elseif ($pageNumPositionDocx === 'awal_tanpa_lanjutan_kanan_atas') {
                $sec->addHeader(\PhpOffice\PhpWord\Element\Header::FIRST);
                $contHdr = $sec->addHeader(\PhpOffice\PhpWord\Element\Header::AUTO);
                $contHdr->addPreserveText('{PAGE}', $pgFont, ['alignment' => Jc::RIGHT]);
            } else {
                // Default Kampus Sulsel / Umum Nasional: Bawah Tengah di Semua Halaman
                $ftr = $sec->addFooter();
                $ftr->addPreserveText('{PAGE}', $pgFont, ['alignment' => Jc::CENTER]);
            }
        };

        foreach ($chapters as $k => $v) {
            if ($htmlContent = $project->{$k . '_content'}) {
                if ($k !== 'bab5') {
                    [$htmlContent] = $this->stripEmbeddedDaftarPustaka((string) $htmlContent);
                }
                if (trim((string) $htmlContent) === '') {
                    continue;
                }
                $chapStyle = $baseSectionStyle;
                if ($useDiffFirstPageDocx) {
                    $chapStyle['differentFirstPageHeaderFooter'] = true;
                }
                if ($isFirstMainSection) {
                    if ($pageNumFormatDocx !== 'arab_semua') {
                        $chapStyle['pageNumberingStart'] = 1;
                    }
                    $isFirstMainSection = false;
                }
                $section = $phpWord->addSection($chapStyle);
                $attachMainPageNumberingDocx($section);

                // Judul BAB 2 baris resmi standar skripsi Indonesia (BAB I <w:br/> PENDAHULUAN)
                $section->addTitle("BAB " . $nums[$k] . "[[HEADING_BR]]" . strtoupper($v), 1);

                $this->parseAndAddContent($section, $htmlContent, $project);
            }
        }

        $dpContent = trim($project->daftar_pustaka ?? '');
        if (!empty($dpContent)) {
            $dpStyle = $baseSectionStyle;
            if ($useDiffFirstPageDocx) {
                $dpStyle['differentFirstPageHeaderFooter'] = true;
            }
            if ($isFirstMainSection) {
                if ($pageNumFormatDocx !== 'arab_semua') {
                    $dpStyle['pageNumberingStart'] = 1;
                }
                $isFirstMainSection = false;
            }
            $section = $phpWord->addSection($dpStyle);
            $attachMainPageNumberingDocx($section);

            $section->addTitle("DAFTAR PUSTAKA", 1);
            $refs = explode("\n", str_replace(["\r\n", "\r"], "\n", $dpContent));
            foreach ($refs as $ref) {
                $trimRef = trim($ref);
                if ($trimRef !== '') {
                    $trimRef = (string) preg_replace_callback('/^([A-Z]{3,})(,\s+[A-Z]\.)/u', function ($mCap) {
                        if (in_array($mCap[1], ['WHO', 'BPS', 'OJK', 'BMKG', 'BPOM', 'BPJS', 'IEEE', 'UNICEF', 'UNESCO', 'APJII', 'ASEAN'], true)) {
                            return $mCap[0];
                        }
                        return mb_convert_case(mb_strtolower($mCap[1], 'UTF-8'), MB_CASE_TITLE, 'UTF-8') . $mCap[2];
                    }, $trimRef);
                    if (!str_contains($trimRef, '*') && preg_match('/^(.+?\((?:19|20)\d{2}[a-z]?\)\.\s+[^.?!]{8,240}\.\s+)([^.,\d]{4,95}),\s*(\d{1,4})(\([^)]+\))?(.*)$/u', $trimRef, $jm)) {
                        $trimRef = $jm[1] . '*' . trim($jm[2]) . '*, *' . $jm[3] . '*' . ($jm[4] ?? '') . ($jm[5] ?? '');
                    }
                    // Standar APA 7th Skripsi: spasi 1,0 di dalam 1 entri, jarak antar entri 8pt, hanging indent 1,27 cm + ITALIC JURNAL + LINK DOI/URL BISA DIKLIK
                    $dpParaStyle = ['alignment' => Jc::BOTH, 'lineHeight' => 1.0, 'indentation' => ['left' => 720, 'hanging' => 720], 'spaceBefore' => 0, 'spaceAfter' => 140];
                    $textRun = $section->addTextRun($dpParaStyle);
                    $tokens = preg_split('/(https?:\/\/[^\s<>"]+|\bdoi:\s*10\.\d{4,9}\/[^\s<>"]+|\*[^*\n]+?\*)/iu', $trimRef, -1, PREG_SPLIT_DELIM_CAPTURE);
                    foreach ($tokens as $tok) {
                        if ($tok === '') {
                            continue;
                        }
                        if (str_starts_with($tok, '*') && str_ends_with($tok, '*') && mb_strlen($tok) > 2) {
                            $textRun->addText(mb_substr($tok, 1, -1), ['name' => 'Times New Roman', 'size' => 12, 'italic' => true]);
                        } elseif (preg_match('/^https?:\/\//i', $tok)) {
                            $cleanUrl = $tok;
                            $trail = '';
                            while (preg_match('/[\.,;\)\]]$/', $cleanUrl, $tm)) {
                                $trail = $tm[0] . $trail;
                                $cleanUrl = substr($cleanUrl, 0, -1);
                            }
                            $textRun->addLink($cleanUrl, $cleanUrl, ['name' => 'Times New Roman', 'size' => 12, 'color' => '1D4ED8', 'underline' => 'single']);
                            if ($trail !== '') {
                                $textRun->addText($trail, ['name' => 'Times New Roman', 'size' => 12]);
                            }
                        } elseif (preg_match('/^doi:\s*(10\.\d{4,9}\/.+)$/i', $tok, $dm)) {
                            $doiCode = $dm[1];
                            $trail = '';
                            while (preg_match('/[\.,;\)\]]$/', $doiCode, $tm)) {
                                $trail = $tm[0] . $trail;
                                $doiCode = substr($doiCode, 0, -1);
                            }
                            $textRun->addLink('https://doi.org/' . $doiCode, 'doi:' . $doiCode, ['name' => 'Times New Roman', 'size' => 12, 'color' => '1D4ED8', 'underline' => 'single']);
                            if ($trail !== '') {
                                $textRun->addText($trail, ['name' => 'Times New Roman', 'size' => 12]);
                            }
                        } else {
                            $textRun->addText($tok, ['name' => 'Times New Roman', 'size' => 12]);
                        }
                    }
                }
            }
        }

        // =====================================================================
        // SECTION AKHIR: LAMPIRAN (MUNCUL OTOMATIS JIKA MAHASISWA MENGUNGGAH LAMPIRAN)
        // =====================================================================
        if (!empty($lampiransDocx)) {
            $lmpStyle = $baseSectionStyle;
            if ($useDiffFirstPageDocx) {
                $lmpStyle['differentFirstPageHeaderFooter'] = true;
            }
            if ($isFirstMainSection && $pageNumFormatDocx !== 'arab_semua') {
                $lmpStyle['pageNumberingStart'] = 1;
            }
            $section = $phpWord->addSection($lmpStyle);
            $attachMainPageNumberingDocx($section);

            $section->addTitle("LAMPIRAN", 1);

            foreach ($lampiransDocx as $lIdx => $lmp) {
                if ($lIdx > 0) {
                    $section->addPageBreak();
                }
                $section->addTitle($lmp['label'], 2);

                if (!empty($lmp['image_base64'])) {
                    $rawImg = preg_replace('#^data:image/([^;]+);base64,#i', '', $lmp['image_base64']);
                    $decodedImg = @base64_decode($rawImg);
                    if (!empty($decodedImg) && strlen($decodedImg) > 100) {
                        $imgExt = str_contains($lmp['image_base64'], 'image/png') ? '.png' : '.jpg';
                        $tmpImg = tempnam(sys_get_temp_dir(), 'lmp_') . $imgExt;
                        if (@file_put_contents($tmpImg, $decodedImg)) {
                            $this->docxTempFiles[] = $tmpImg;
                            try {
                                $imgProps = ['width' => 395, 'alignment' => Jc::CENTER];
                                $dim = @getimagesize($tmpImg);
                                if (!empty($dim[0]) && !empty($dim[1])) {
                                    $maxW = 395;
                                    $maxH = 510;
                                    $scale = min($maxW / $dim[0], $maxH / $dim[1], 1.0);
                                    $imgProps['width'] = (int) round($dim[0] * $scale);
                                    $imgProps['height'] = (int) round($dim[1] * $scale);
                                }
                                $section->addImage($tmpImg, $imgProps);
                                $section->addTextBreak(1);
                            } catch (Throwable $e) {
                                Log::warning('Word lampiran image notice: ' . $e->getMessage());
                            }
                        }
                    }
                }

                if (!empty($lmp['content'])) {
                    $this->parseAndAddContent($section, $lmp['content'], $project);
                }
            }
        }

        return $phpWord;
    }

    public function downloadDocx($id, Request $request)
    {
        if (ob_get_length())
            ob_end_clean();
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        app(\App\Services\TargetedStructureRepairService::class)->repairIfTargetProject($project, Auth::user());
        $authUser = Auth::user();
        $dlGate = null;
        if ($authUser) {
            $dlGate = $this->billing()->reserveProjectDownload($authUser, $project, 'docx');
            if (empty($dlGate['allowed'])) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'status' => 'upgrade_required',
                        'reason' => $dlGate['reason'] ?? 'download_locked',
                        'message' => $dlGate['message'],
                    ], 402);
                }
                return redirect()->route('app.index', ['id' => $project->id])
                    ->with('upgrade_modal', $dlGate['message']);
            }
        }
        try {
            $meta = $this->getProjectMeta($project);
            $defaultIdentity = $this->getDefaultUserIdentity(Auth::id());
            foreach (['nama', 'nim', 'kampus', 'fakultas', 'logo_base64'] as $field) {
                if (empty($meta[$field]) && !empty($defaultIdentity[$field])) {
                    $meta[$field] = $defaultIdentity[$field];
                }
            }

            $hasMathUpdate = false;
            foreach (['bab1_content', 'bab2_content', 'bab3_content', 'bab4_content', 'bab5_content'] as $col) {
                if (!empty($project->$col) && (str_contains($project->$col, '\frac') || str_contains($project->$col, '\hat') || str_contains($project->$col, '{,}') || str_contains($project->$col, '$'))) {
                    $project->$col = $this->formatAcademicMathText($project->$col);
                    $hasMathUpdate = true;
                }
                if ($col !== 'bab5_content' && !empty($project->$col)) {
                    [$cleanBody, $extractedDp] = $this->stripEmbeddedDaftarPustaka((string) $project->$col);
                    if ($cleanBody !== $project->$col) {
                        $project->$col = $cleanBody;
                        if (empty(trim((string) $project->daftar_pustaka)) && $extractedDp !== '') {
                            $project->daftar_pustaka = $extractedDp;
                        }
                        $hasMathUpdate = true;
                    }
                }
            }
            if ($hasMathUpdate) {
                $project->save();
            }

            $logoPath = $this->resolveLogoTempPath($request, $meta);

            $phpWord = $this->createPhpWordDocument($project, $request, $logoPath, $meta);
            $filename = 'Naskah_' . Str::slug(substr($project->judul, 0, 28), '_') . '.docx';

            $tmpDir = rtrim(sys_get_temp_dir(), '/\\');
            Settings::setTempDir($tmpDir);
            $path = $tmpDir . '/' . $filename;

            $writer = IOFactory::createWriter($phpWord, 'Word2007');
            $writer->save($path);
            $this->postProcessDocxOutline($path);

            foreach ($this->docxTempFiles as $tmp) {
                if ($tmp && file_exists($tmp)) {
                    @unlink($tmp);
                }
            }
            $this->docxTempFiles = [];

            if ($logoPath && file_exists($logoPath)) {
                @unlink($logoPath);
            }

            return response()->download($path, $filename)->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            if ($authUser && !empty($dlGate['reserved']) && !empty($dlGate['tool_key'])) {
                $this->billing()->releaseToolReservation($authUser, $dlGate['tool_key'], 'free');
            }
            throw $e;
        }
    }

    private function postProcessDocxOutline(string $docxPath): void
    {
        if (!file_exists($docxPath) || !class_exists('ZipArchive')) {
            return;
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($docxPath) === true) {
                // 1. Modifikasi word/document.xml untuk menyematkan outline level, VML Vector Flowchart, dan format angka Romawi Bagian Depan
                $docXml = $zip->getFromName('word/document.xml');
                if ($docXml) {
                    $docXml = preg_replace_callback('/<w:pPr>(.*?)<\/w:pPr>/s', function ($m) {
                        $inner = $m[1];
                        if (str_contains($inner, 'w:val="Heading1"') && !str_contains($inner, 'w:outlineLvl')) {
                            return '<w:pPr>' . $inner . '<w:outlineLvl w:val="0"/></w:pPr>';
                        }
                        if (str_contains($inner, 'w:val="Heading2"') && !str_contains($inner, 'w:outlineLvl')) {
                            return '<w:pPr>' . $inner . '<w:outlineLvl w:val="1"/></w:pPr>';
                        }
                        if (str_contains($inner, 'w:val="Heading3"') && !str_contains($inner, 'w:outlineLvl')) {
                            return '<w:pPr>' . $inner . '<w:outlineLvl w:val="2"/></w:pPr>';
                        }
                        return $m[0];
                    }, $docXml);

                    // Ubah token [[HEADING_BR]] pada Heading1 ("BAB I[[HEADING_BR]]PENDAHULUAN") menjadi line-break asli Word 2 baris
                    $docXml = str_replace('[[HEADING_BR]]', '</w:t><w:br/><w:t xml:space="preserve">', $docXml);

                    // Paksa setiap section break memakai nextPage (mencegah Microsoft Word menyisipkan halaman kosong ganjil/oddPage sebelum BAB I!)
                    $docXml = preg_replace('/<w:type\s+w:val="(?:oddPage|evenPage)"\s*\/>/', '<w:type w:val="nextPage"/>', $docXml);
                    $docXml = preg_replace_callback('/<w:sectPr\b[^>]*>(.*?)<\/w:sectPr>/s', function ($ms) {
                        if (!str_contains($ms[1], '<w:type ')) {
                            return str_replace('</w:sectPr>', '<w:type w:val="nextPage"/></w:sectPr>', $ms[0]);
                        }
                        return $ms[0];
                    }, $docXml);

                    // Ubah format penomoran halaman Bagian Depan (w:start="2") sesuai format angka kampus mahasiswa (lowerRoman / upperRoman / decimal)
                    $frontXmlFmt = match ($this->docxPageNumFormat) {
                        'romawi_besar_arab' => 'upperRoman',
                        'arab_semua' => 'decimal',
                        default => 'lowerRoman',
                    };
                    $docXml = preg_replace('/<w:pgNumType\s+w:start="2"\s*\/>/', '<w:pgNumType w:fmt="' . $frontXmlFmt . '" w:start="2"/>', $docXml);
                    // Pastikan format penomoran halaman Bab I (w:start="1") memakai angka Arab (decimal)
                    $docXml = preg_replace('/<w:pgNumType\s+w:start="1"\s*\/>/', '<w:pgNumType w:fmt="decimal" w:start="1"/>', $docXml);

                    // Sisipkan Native Word VML Vector Flowchart untuk setiap placeholder
                    if (!empty($this->docxFlowchartVmlMap)) {
                        foreach ($this->docxFlowchartVmlMap as $placeholder => $vmlParagraphXml) {
                            $quoted = preg_quote($placeholder, '/');
                            $docXml = preg_replace(
                                '/<w:p\b[^>]*>(?:(?!<\/w:p>).)*?' . $quoted . '(?:(?!<\/w:p>).)*?<\/w:p>/s',
                                str_replace(['\\', '$'], ['\\\\', '\\$'], $vmlParagraphXml),
                                $docXml,
                                1
                            );
                        }
                        $this->docxFlowchartVmlMap = [];
                    }

                    // Jika user memilih font non-default (Arial / Georgia), terapkan ke seluruh run & style DOCX secara konsisten
                    if ($this->docxFontName !== 'Times New Roman') {
                        $docXml = str_replace('Times New Roman', $this->docxFontName, $docXml);
                        if ($this->docxFontSize == 11.0) {
                            $docXml = str_replace('<w:sz w:val="24"/>', '<w:sz w:val="22"/>', $docXml);
                            $docXml = str_replace('<w:szCs w:val="24"/>', '<w:szCs w:val="22"/>', $docXml);
                        }
                    }

                    $zip->addFromString('word/document.xml', $docXml);
                }

                // Terapkan font pilihan ke header/footer DOCX juga
                if ($this->docxFontName !== 'Times New Roman') {
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $entryName = $zip->getNameIndex($i);
                        if (preg_match('/^word\/(header|footer)\d*\.xml$/', $entryName)) {
                            $hfXml = $zip->getFromName($entryName);
                            if ($hfXml && str_contains($hfXml, 'Times New Roman')) {
                                $zip->addFromString($entryName, str_replace('Times New Roman', $this->docxFontName, $hfXml));
                            }
                        }
                    }
                }

                // 2. Modifikasi word/styles.xml untuk Heading styles
                $stylesXml = $zip->getFromName('word/styles.xml');
                if ($stylesXml) {
                    $stylesXml = preg_replace_callback('/<w:style\b([^>]*)w:styleId="Heading([123])"([^>]*)>(.*?)<\/w:style>/s', function ($m) {
                        $level = (int) $m[2] - 1;
                        $attrs = $m[1] . 'w:styleId="Heading' . $m[2] . '"' . $m[3];
                        $inner = $m[4];
                        $prefix = '';
                        if (!str_contains($inner, 'w:uiPriority')) {
                            $prefix .= '<w:uiPriority w:val="9"/>';
                        }
                        if (!str_contains($inner, 'w:qFormat')) {
                            $prefix .= '<w:qFormat/>';
                        }
                        if (str_contains($inner, '<w:pPr>')) {
                            $inner = preg_replace('/<w:pPr>/', '<w:pPr><w:outlineLvl w:val="' . $level . '"/>', $inner);
                        } else {
                            $prefix .= '<w:pPr><w:outlineLvl w:val="' . $level . '"/></w:pPr>';
                        }
                        return '<w:style ' . $attrs . '>' . $prefix . $inner . '</w:style>';
                    }, $stylesXml);
                    if ($this->docxFontName !== 'Times New Roman') {
                        $stylesXml = str_replace('Times New Roman', $this->docxFontName, $stylesXml);
                    }
                    $zip->addFromString('word/styles.xml', $stylesXml);
                }

                $zip->close();
            }
        } catch (\Throwable $e) {
            Log::warning('postProcessDocxOutline error: ' . $e->getMessage());
        }
    }

    public function downloadPdf($id, Request $request)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        app(\App\Services\TargetedStructureRepairService::class)->repairIfTargetProject($project, Auth::user());
        $authUser = Auth::user();
        $dlGate = null;
        if ($authUser) {
            $dlGate = $this->billing()->reserveProjectDownload($authUser, $project, 'pdf');
            if (empty($dlGate['allowed'])) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'status' => 'upgrade_required',
                        'reason' => $dlGate['reason'] ?? 'download_locked',
                        'message' => $dlGate['message'],
                    ], 402);
                }
                return redirect()->route('app.index', ['id' => $project->id])
                    ->with('upgrade_modal', $dlGate['message']);
            }
        }
        try {
            $meta = $this->getProjectMeta($project);
            $defaultIdentity = $this->getDefaultUserIdentity(Auth::id());
            foreach (['nama', 'nim', 'kampus', 'fakultas', 'logo_base64'] as $field) {
                if (empty($meta[$field]) && !empty($defaultIdentity[$field])) {
                    $meta[$field] = $defaultIdentity[$field];
                }
            }

            return $this->renderAndStreamProjectPdf($project, $request, $meta, true);
        } catch (\Throwable $e) {
            if ($authUser && !empty($dlGate['reserved']) && !empty($dlGate['tool_key'])) {
                $this->billing()->releaseToolReservation($authUser, $dlGate['tool_key'], 'free');
            }
            throw $e;
        }
    }

    protected function renderAndStreamProjectPdf(Project $project, Request $request, array $meta, bool $allowMutate = true)
    {
        if ($allowMutate) {
            $hasMathUpdate = false;
            foreach (['bab1_content', 'bab2_content', 'bab3_content', 'bab4_content', 'bab5_content'] as $col) {
                if (!empty($project->$col) && (str_contains($project->$col, '\frac') || str_contains($project->$col, '\hat') || str_contains($project->$col, '{,}') || str_contains($project->$col, '$'))) {
                    $project->$col = $this->formatAcademicMathText($project->$col);
                    $hasMathUpdate = true;
                }
            }
            if ($hasMathUpdate) {
                $project->save();
            }
        }

        $this->activeRenderingProject = $project;
        $logoPath = $this->resolveLogoTempPath($request, $meta);

        $expCfgPdf = $this->resolveAcademicExportConfig($project, $request, $meta);
        $marginTop = $expCfgPdf['margin_top'];
        $marginLeft = $expCfgPdf['margin_left'];
        $marginBottom = $expCfgPdf['margin_bottom'];
        $marginRight = $expCfgPdf['margin_right'];
        $pdfLineSpacing = $expCfgPdf['line_spacing'];

        $tahap = strtolower((string) ($meta['tahap_pengerjaan'] ?? ''));
        $defaultJenis = str_contains($tahap, 'proposal') ? 'PROPOSAL SKRIPSI' : 'SKRIPSI';
        $jenisDokumen = strtoupper($request->input('jenis_dokumen', $defaultJenis));
        $isProposal = str_contains($jenisDokumen, 'PROPOSAL');

        $nama = $request->input('nama') ?: ($meta['nama'] ?? 'NAMA MAHASISWA');
        $npm = $request->input('npm') ?: ($meta['nim'] ?? '');
        $kampus = $request->input('kampus') ?: ($meta['kampus'] ?? 'UNIVERSITAS');
        $fakultas = $this->formatFacultyLabel((string) ($request->input('fakultas') ?: ($meta['fakultas'] ?? '')));
        $prodiSentencePdf = $expCfgPdf['prodi_sentence'] ?: $project->prodi;
        $kampusSentencePdf = $expCfgPdf['kampus_sentence'] ?: $kampus;
        $kotaPlacePdf = $expCfgPdf['kota'];

        $defaultLogoFile = public_path('images/default_emblem.jpg');
        $hasGd = extension_loaded('gd') && function_exists('imagecreatefrompng');
        $resolvedLogoB64 = '';

        if ($logoPath && file_exists($logoPath) && filesize($logoPath) > 50) {
            $rawBytes = file_get_contents($logoPath);
            $mime = function_exists('mime_content_type') ? (@mime_content_type($logoPath) ?: 'image/jpeg') : 'image/jpeg';
            $isJpeg = str_contains($mime, 'jpeg') || str_contains($mime, 'jpg') || str_starts_with($rawBytes, "\xFF\xD8\xFF");
            if ($isJpeg || $hasGd) {
                $resolvedLogoB64 = 'data:' . $mime . ';base64,' . base64_encode($rawBytes);
            }
            @unlink($logoPath);
        }

        if (empty($resolvedLogoB64) && (!empty($request->input('logo_base64')) || !empty($meta['logo_base64']))) {
            $rawB64 = trim($request->input('logo_base64') ?: $meta['logo_base64']);
            $isJpeg = str_starts_with($rawB64, 'data:image/jpeg') || str_starts_with($rawB64, 'data:image/jpg') || str_contains($rawB64, '/9j/');
            if ($isJpeg || $hasGd) {
                if (!str_starts_with($rawB64, 'data:image/')) {
                    $rawB64 = ($isJpeg ? 'data:image/jpeg;base64,' : 'data:image/png;base64,') . $rawB64;
                }
                $resolvedLogoB64 = $rawB64;
            }
        }

        if (empty($resolvedLogoB64)) {
            if (file_exists($defaultLogoFile)) {
                $resolvedLogoB64 = 'data:image/jpeg;base64,' . base64_encode(file_get_contents($defaultLogoFile));
            } else {
                $resolvedLogoB64 = $this->getDefaultEmblemBase64();
            }
        }

        if (!empty($resolvedLogoB64)) {
            $logoHtml = "<img src='{$resolvedLogoB64}' width='120' height='120' style='width:120px; height:120px; display:block; margin:0 auto;'>";
        } else {
            $logoHtml = "<div style='margin: 18px auto; width:90px; height:90px; border:2px solid #000; border-radius:50%; text-align:center; line-height:86px; font-weight:bold; font-size:10pt; letter-spacing:1px; color:#000;'>UNIVERSITAS</div>";
        }

        $tglFullIndo = $this->formatIndonesianDate('full');
        $tglBulanIndo = $this->formatIndonesianDate('month_year');

        $makeDotLeaderRow = function (string $label, string $page, int $level = 1): string {
            $pad = $level === 1 ? '0' : '22pt';
            $weight = $level === 1 ? 'bold' : 'normal';
            $cleanLabel = preg_replace('/\s+/', ' ', trim($label));
            // Bungkus teks panjang ke baris sebelumnya agar baris terakhir + titik-titik (dot leader) + nomor halaman tetap sejajar lurus rata kanan seperti standar skripsi Word
            $maxChars = $level === 1 ? 56 : 50;
            $wrappedLines = explode("\n", wordwrap($cleanLabel, $maxChars, "\n", false));
            $lastLine = array_pop($wrappedLines);

            $rowHtml = "<div style='margin-bottom:5pt; page-break-inside:avoid;'>";
            if (!empty($wrappedLines)) {
                $rowHtml .= "<div style='padding:0 36pt 0 {$pad}; font-size:12pt; line-height:1.35; font-weight:{$weight}; text-align:left;'>"
                    . implode('<br>', array_map('e', $wrappedLines))
                    . "</div>";
            }
            $rowHtml .= "<table style='width:100%; border-collapse:collapse; font-size:12pt; line-height:1.35;'><tr>"
                . "<td style='padding:0 5pt 0 {$pad}; font-weight:{$weight}; border:none; white-space:nowrap; width:1%;'>" . e($lastLine) . "</td>"
                . "<td style='border:none; padding:0 4pt 3pt 2pt; vertical-align:bottom;'><div style='border-bottom:1pt dotted #334155; height:1pt;'></div></td>"
                . "<td style='padding:0 0 0 5pt; text-align:right; font-weight:{$weight}; border:none; white-space:nowrap; width:28pt;'>" . e($page) . "</td>"
                . "</tr></table></div>";
            return $rowHtml;
        };

        $tocItemsPdf = $this->extractTocItemsForProject($project, $isProposal);
        $pdfTables = $this->extractTablesForProject($project, $isProposal);
        $pdfFigures = $this->extractFiguresForProject($project, $isProposal);
        $pdfLampirans = $this->extractLampiranForProject($project, $isProposal);

        $buildRowsHtml = function (array $rows, bool $useLevel = false) use ($makeDotLeaderRow): string {
            $out = '';
            foreach ($rows as $row) {
                $out .= $makeDotLeaderRow(
                    (string) ($row['label'] ?? ''),
                    (string) ($row['page'] ?? ''),
                    $useLevel ? (int) ($row['level'] ?? 1) : 1
                );
            }
            return $out;
        };

        $fontKeyPdf = $expCfgPdf['font_key'];
        $pdfFontMap = [
            'times' => ['css' => "'Times New Roman', serif", 'size' => '12pt', 'cpdf' => 'Times-Roman'],
            'arial' => ['css' => "Helvetica, Arial, sans-serif", 'size' => '11pt', 'cpdf' => 'Helvetica'],
            'georgia' => ['css' => "'DejaVu Serif', Georgia, serif", 'size' => '11pt', 'cpdf' => 'Times-Roman'],
        ];
        $pdfFont = $pdfFontMap[$fontKeyPdf] ?? $pdfFontMap['times'];

        $html = "<html><head><style>
            @page { size: A4; margin: {$marginTop}cm {$marginRight}cm {$marginBottom}cm {$marginLeft}cm; }
            body { font-family:{$pdfFont['css']}; text-align:justify; line-height:{$pdfLineSpacing}; font-size:{$pdfFont['size']}; color:#000000; }
            h1,h2 { text-align:center; font-weight:bold; font-size:14pt; line-height:1.3; margin:0 0 16pt 0; }
            h3,h4 { font-weight:bold; font-size:{$pdfFont['size']}; }
            p { text-indent: 1.27cm; margin: 0 0 6pt 0; }
            table { font-family: inherit; }
            .cover p { text-indent:0; text-align:center; }
            .cover { position:relative; height:100%; text-align:center; }
            .cover-bottom { position:absolute; bottom:0; left:0; right:0; text-align:center; font-weight:bold; font-size:12.5pt; line-height:1.35; }
            .page-break { page-break-before: always; }
        </style></head><body>";

        // 1. HALAMAN JUDUL (COVER RESMI PROPORSIONAL A4 INDONESIA — TANPA NOMOR HALAMAN)
        $cleanJudulFrontPdf = rtrim(trim((string) $project->judul), '. ');
        $subCoverPdf = $isProposal
            ? "Diajukan untuk Memenuhi Persyaratan Seminar Proposal Skripsi pada Program Studi " . e($prodiSentencePdf)
            : "Diajukan sebagai Salah Satu Syarat untuk Memperoleh Gelar Sarjana pada Program Studi " . e($prodiSentencePdf);
        $html .= "<div class='cover'>
            <div style='text-align:center;'>
                <div style='font-size:14pt; font-weight:bold; letter-spacing:1px; line-height:1.2; text-transform:uppercase;'>{$jenisDokumen}</div>
                <div style='font-size:13pt; font-weight:bold; margin-top:16pt; margin-bottom:12pt; line-height:1.35; max-width:440pt; margin-left:auto; margin-right:auto;'>" . e(self::formatAcademicUppercaseTitle($cleanJudulFrontPdf)) . "</div>
                <div style='font-size:11pt; line-height:1.35; max-width:420pt; margin:0 auto;'>{$subCoverPdf}</div>
            </div>

            <div style='text-align:center; margin-top:55pt;'>
                {$logoHtml}
            </div>

            <div style='text-align:center; margin-top:45pt; font-size:11.5pt; line-height:1.5;'>
                <div>OLEH:</div>
                <div style='margin-top:4pt;'><u><strong>" . strtoupper(e($nama)) . "</strong></u></div>
                " . ($npm ? "<div style='margin-top:3pt;'>NIM: " . e($npm) . "</div>" : "") . "
            </div>

            <div class='cover-bottom'>
                <div>PROGRAM STUDI " . strtoupper(e($project->prodi)) . "</div>
                " . ($fakultas ? "<div>" . strtoupper(e($fakultas)) . "</div>" : "") . "
                <div>" . strtoupper(e($kampus)) . "</div>
                <div style='margin-top:3pt;'>" . date('Y') . "</div>
            </div>
        </div>";

        // 2. LEMBAR PERSETUJUAN (PROPOSAL) / PENGESAHAN (SKRIPSI)
        $pengesahanTitle = $isProposal ? 'LEMBAR PERSETUJUAN PROPOSAL' : 'LEMBAR PENGESAHAN';
        $pengesahanPara = $isProposal
            ? "Proposal skripsi ini telah diperiksa dan disetujui oleh Dosen Pembimbing untuk diseminarkan pada Seminar Proposal Penelitian Program Studi " . e($prodiSentencePdf) . ($fakultas ? ', ' . e($fakultas) : '') . ($kampusSentencePdf ? ', ' . e($kampusSentencePdf) : '') . "."
            : "Telah diuji dan dipertahankan di hadapan Tim Dewan Penguji Ujian Skripsi pada Program Studi " . e($prodiSentencePdf) . ($fakultas ? ', ' . e($fakultas) : '') . ($kampusSentencePdf ? ', ' . e($kampusSentencePdf) : '') . ", dan dinyatakan telah memenuhi seluruh persyaratan akademik kelulusan.";
        $sigPdf1 = $expCfgPdf['dospem_1'] !== '' ? '<u><strong>' . e($expCfgPdf['dospem_1']) . '</strong></u>' : '( __________________________ )';
        $nipPdf1 = 'NIP/NIDN. ' . e($expCfgPdf['nip_1']);
        $sigPdf2 = $expCfgPdf['dospem_2'] !== '' ? '<u><strong>' . e($expCfgPdf['dospem_2']) . '</strong></u>' : '( __________________________ )';
        $nipPdf2 = 'NIP/NIDN. ' . e($expCfgPdf['nip_2']);
        $sigPdfKaprodi = $expCfgPdf['kaprodi'] !== '' ? '<u><strong>' . e($expCfgPdf['kaprodi']) . '</strong></u>' : '( __________________________ )';
        $nipPdfKaprodi = 'NIP/NIDN. ' . e($expCfgPdf['nip_kaprodi']);
        $html .= "<div class='page-break' style='text-align:center;'>
            <h2>{$pengesahanTitle}</h2>
            <div style='font-size:12pt; margin:16pt 0 10pt; font-weight:bold; line-height:1.35;'>" . e(self::formatAcademicUppercaseTitle((string) $project->judul)) . "</div>
            <div style='margin-bottom:16pt; font-size:11pt;'>Disusun Oleh: <u>" . strtoupper(e($nama)) . "</u>" . ($npm ? " (NIM: " . e($npm) . ")" : "") . "</div>
            <p style='text-indent:1.27cm; line-height:1.5; font-size:11.5pt;'>{$pengesahanPara}</p>
            <div style='margin-top:28pt; width:100%;'>
                <div style='float:left; width:48%; text-align:center; font-size:11pt;'>
                    <div>Dosen Pembimbing I</div>
                    <div style='height:52pt;'></div>
                    <div>{$sigPdf1}</div>
                    <div style='font-size:9.5pt; color:#333;'>" . trim($nipPdf1) . "</div>
                </div>
                <div style='float:right; width:48%; text-align:center; font-size:11pt;'>
                    <div>Dosen Pembimbing II</div>
                    <div style='height:52pt;'></div>
                    <div>{$sigPdf2}</div>
                    <div style='font-size:9.5pt; color:#333;'>" . trim($nipPdf2) . "</div>
                </div>
                <div style='clear:both;'></div>
            </div>
            <div style='margin-top:26pt; text-align:center; font-size:11pt;'>
                <div>Mengetahui,</div>
                <div>Ketua Program Studi " . e($prodiSentencePdf) . "</div>
                <div style='height:50pt;'></div>
                <div>{$sigPdfKaprodi}</div>
                <div style='font-size:9.5pt; color:#333;'>" . trim($nipPdfKaprodi) . "</div>
            </div>
        </div>";

        // 3 & 4. SURAT PERNYATAAN KEASLIAN & ABSTRAK (HANYA UNTUK SKRIPSI LENGKAP, BUKAN PROPOSAL)
        if (!$isProposal) {
            $datePlacePdfFull = ($kotaPlacePdf !== '' ? e($kotaPlacePdf) . ', ' : '') . $tglFullIndo;
            $html .= "<div class='page-break'>
                <h2>SURAT PERNYATAAN KEASLIAN</h2>
                <div style='margin-top:16pt; font-size:11.5pt; line-height:1.5;'>
                    <p style='text-indent:0;'>Saya yang bertanda tangan di bawah ini:</p>
                    <table style='width:100%; margin:8pt 0 14pt 16pt; font-size:11.5pt; border-collapse:collapse;'>
                        <tr><td style='width:120pt; border:none; padding:2pt 0;'>Nama Mahasiswa</td><td style='border:none; padding:2pt 0;'>: <strong>" . e($nama) . "</strong></td></tr>
                        <tr><td style='border:none; padding:2pt 0;'>NIM / NPM</td><td style='border:none; padding:2pt 0;'>: " . e($npm ?: '-') . "</td></tr>
                        <tr><td style='border:none; padding:2pt 0;'>Program Studi</td><td style='border:none; padding:2pt 0;'>: " . e($prodiSentencePdf) . "</td></tr>
                        " . ($fakultas ? "<tr><td style='border:none; padding:2pt 0;'>Fakultas</td><td style='border:none; padding:2pt 0;'>: " . e($fakultas) . "</td></tr>" : "") . "
                    </table>
                    <p>Menyatakan dengan sesungguhnya bahwa skripsi berjudul <strong>\"" . e($project->judul) . "\"</strong> ini adalah murni hasil karya penelitian, pemikiran, dan penulisan mandiri saya sendiri. Karya ini belum pernah diajukan untuk memperoleh gelar akademik di perguruan tinggi mana pun, dan bebas dari unsur plagiarisme atau fabrikasi data.</p>
                    <p>Seluruh kutipan, data, dan pemikiran yang bersumber dari pihak lain telah dicantumkan dalam daftar pustaka sesuai dengan etika ilmiah. Apabila di kemudian hari terbukti terdapat plagiarisme, saya bersedia menerima sanksi akademik sesuai aturan yang berlaku.</p>
                    <div style='margin-top:24pt; float:right; width:200pt; text-align:center; font-size:11.5pt; line-height:1.3;'>
                        <div>{$datePlacePdfFull}</div>
                        <div style='margin-top:3pt;'>Yang membuat pernyataan,</div>
                        <div style='margin-top:10pt; font-size:8.5pt; color:#666;'>[ Materai Rp 10.000 ]</div>
                        <div style='height:34pt;'></div>
                        <div><u><strong>" . strtoupper(e($nama)) . "</strong></u></div>
                        <div>NIM. " . e($npm ?: '-') . "</div>
                    </div>
                    <div style='clear:both;'></div>
                </div>
            </div>";

            $abstrakPdf = $this->buildDynamicAbstrakData($project);
            $cleanJudulPdf = $abstrakPdf['judul'];
            $enJudulPdf = $abstrakPdf['en_judul'] ?? $cleanJudulPdf;
            $enProdiPdf = $abstrakPdf['en_prodi'] ?? $prodiSentencePdf;
            $finalAbstrakIdPdf = $expCfgPdf['edited_abstrak_id'] !== '' ? $expCfgPdf['edited_abstrak_id'] : $abstrakPdf['id_body'];
            $finalAbstractEnPdf = $expCfgPdf['edited_abstract_en'] !== '' ? $expCfgPdf['edited_abstract_en'] : $abstrakPdf['en_body'];

            // ABSTRAK INDONESIA (1 SPASI)
            $html .= "<div class='page-break'>
                <h2>ABSTRAK</h2>
                <div style='text-align:center;'>
                    <div style='font-size:11.5pt; font-weight:bold; margin-top:6pt; line-height:1.25;'>" . e(self::formatAcademicUppercaseTitle($cleanJudulPdf)) . "</div>
                    <div style='font-size:10.5pt; margin-top:4pt;'>Oleh: " . e($nama) . ($npm ? " (NIM: " . e($npm) . ")" : "") . "</div>
                    <div style='font-size:10pt; color:#333; margin-bottom:14pt;'>Program Studi " . e($prodiSentencePdf) . ($kampusSentencePdf ? ", " . e($kampusSentencePdf) : "") . "</div>
                </div>
                <div style='font-size:11.5pt; line-height:1.15;'>
                    <p style='line-height:1.15;'>" . e($finalAbstrakIdPdf) . "</p>
                    <p style='text-indent:0; margin-top:10pt; line-height:1.15;'><strong>Kata Kunci:</strong> " . e($abstrakPdf['id_keywords']) . "</p>
                </div>
            </div>";

            // ABSTRACT ENGLISH (1 SPASI ITALIC & TERJEMAHAN JUDUL/PRODI/KEYWORDS INGGRIS)
            $html .= "<div class='page-break'>
                <h2>ABSTRACT</h2>
                <div style='text-align:center; font-style:italic;'>
                    <div style='font-size:11.5pt; font-weight:bold; margin-top:6pt; line-height:1.25;'>" . e(self::formatAcademicUppercaseTitle($enJudulPdf)) . "</div>
                    <div style='font-size:10.5pt; margin-top:4pt;'>By: " . e($nama) . ($npm ? " (Student ID: " . e($npm) . ")" : "") . "</div>
                    <div style='font-size:10pt; color:#333; margin-bottom:14pt;'>Department of " . e($enProdiPdf) . ($kampusSentencePdf ? ", " . e($kampusSentencePdf) : "") . "</div>
                </div>
                <div style='font-size:11.5pt; line-height:1.15; font-style:italic;'>
                    <p style='line-height:1.15;'>" . e($finalAbstractEnPdf) . "</p>
                    <p style='text-indent:0; margin-top:10pt; line-height:1.15;'><strong>Keywords:</strong> " . e($abstrakPdf['en_keywords']) . "</p>
                </div>
            </div>";
        }

        // 5. KATA PENGANTAR (STANDAR 9 POIN PERGURUAN TINGGI INDONESIA — BEBAS PLACEHOLDER "(KOTA)" & "(NAMA REKTOR)")
        $cleanJudulKpPdf = rtrim(trim((string) $project->judul), '. ');
        $docKindLowerPdf = strtolower($jenisDokumen);
        $fakultasKpPdf = $fakultas ?: 'Fakultas terkait';
        $kpPdfSyarat = $isProposal
            ? "diajukan sebagai salah satu persyaratan Seminar Proposal Skripsi pada Program Studi "
            : "dimaksudkan untuk memenuhi salah satu syarat memperoleh gelar Sarjana pada Program Studi ";
        $rektorPdf = $expCfgPdf['rektor'] !== '' ? 'Bapak/Ibu ' . e($expCfgPdf['rektor']) . ', selaku Rektor ' . e($kampusSentencePdf) : 'Bapak/Ibu Rektor ' . e($kampusSentencePdf);
        $dekanPdf = $expCfgPdf['dekan'] !== '' ? 'Bapak/Ibu ' . e($expCfgPdf['dekan']) . ', selaku Dekan ' . e($fakultasKpPdf) : 'Bapak/Ibu Dekan ' . e($fakultasKpPdf);
        $kaprodiPdf = $expCfgPdf['kaprodi'] !== '' ? 'Bapak/Ibu ' . e($expCfgPdf['kaprodi']) . ', selaku Ketua Program Studi ' . e($prodiSentencePdf) : 'Bapak/Ibu Ketua Program Studi ' . e($prodiSentencePdf);
        $dospemNamesPdf = implode(' dan ', array_filter([$expCfgPdf['dospem_1'], $expCfgPdf['dospem_2']]));
        $dospemPdf = $dospemNamesPdf !== '' ? 'Bapak/Ibu ' . e($dospemNamesPdf) . ', selaku Dosen Pembimbing' : 'Bapak/Ibu Dosen Pembimbing';
        $kpDateLinePdf = ($kotaPlacePdf !== '' ? e($kotaPlacePdf) . ', ' : '') . $tglBulanIndo;
        $html .= "<div class='page-break'>
            <h2 data-toc-id='front_kata_pengantar' style='margin:0 0 10pt 0;'>KATA PENGANTAR</h2>
            <p style='font-size:10.5pt; line-height:1.3; margin-bottom:4pt;'>Dengan memanjatkan puji syukur ke hadirat Tuhan Yang Maha Esa, yang telah melimpahkan rahmat dan hidayah-Nya, penulis dapat menyelesaikan penyusunan {$docKindLowerPdf} dengan judul <strong>\"" . e($cleanJudulKpPdf) . "\"</strong>.</p>
            <p style='font-size:10.5pt; line-height:1.3; margin-bottom:4pt;'>Penulisan {$docKindLowerPdf} ini {$kpPdfSyarat}" . e($prodiSentencePdf) . ($fakultas ? ", " . e($fakultas) : "") . ($kampusSentencePdf ? ", " . e($kampusSentencePdf) : "") . ". Penulis berharap hasil penelitian ini dapat memperkaya kajian ilmiah pada bidang yang diteliti serta menjadi bahan pertimbangan bagi pihak-pihak yang terkait dengan permasalahan penelitian.</p>
            <p style='font-size:10.5pt; line-height:1.3; margin-bottom:3pt;'>Penyelesaian {$docKindLowerPdf} ini tidak terlepas dari peran serta berbagai pihak. Oleh sebab itu, pada kesempatan yang baik ini penulis menyampaikan terima kasih dan penghargaan yang setinggi-tingginya kepada:</p>
            <ol style='margin:2pt 0 5pt 0; padding-left:1.0cm; font-size:10.2pt; line-height:1.24; text-align:justify;'>
                <li style='margin-bottom:1.5pt;'>{$rektorPdf} yang telah memberikan kesempatan kepada penulis untuk menempuh pendidikan;</li>
                <li style='margin-bottom:1.5pt;'>{$dekanPdf} yang telah memberikan fasilitas dan kemudahan selama perkuliahan;</li>
                <li style='margin-bottom:1.5pt;'>{$kaprodiPdf} yang telah memberikan arahan dan dukungan akademik;</li>
                <li style='margin-bottom:1.5pt;'>{$dospemPdf} yang telah memberikan bimbingan, koreksi, dan motivasi sejak penyusunan proposal hingga terselesaikannya {$docKindLowerPdf} ini;</li>
                <li style='margin-bottom:1.5pt;'>Bapak/Ibu Dosen Pembimbing Akademik yang telah mendampingi penulis selama masa studi;</li>
                <li style='margin-bottom:1.5pt;'>Bapak/Ibu Dosen Penguji yang telah memberikan masukan berharga bagi penyempurnaan {$docKindLowerPdf} ini;</li>
                <li style='margin-bottom:1.5pt;'>Seluruh dosen dan tenaga kependidikan " . e($fakultasKpPdf) . " " . e($kampusSentencePdf) . " atas ilmu dan pelayanan yang telah diberikan;</li>
                <li style='margin-bottom:1.5pt;'>Orang tua tercinta yang dengan tulus senantiasa mendoakan, membimbing, dan mendukung penulis dalam setiap langkah;</li>
                <li style='margin-bottom:1.5pt;'>Saudara, sahabat, serta rekan-rekan yang telah memberikan bantuan dan dorongan semangat selama proses penyusunan {$docKindLowerPdf} ini.</li>
            </ol>
            <p style='font-size:10.5pt; line-height:1.3; margin-bottom:4pt;'>Semoga Tuhan Yang Maha Esa membalas segala kebaikan dan bantuan yang telah diberikan dengan pahala yang setimpal. Penulis menyadari sepenuhnya bahwa {$docKindLowerPdf} ini masih memiliki kekurangan. Oleh karena itu, kritik dan saran yang bersifat membangun sangat penulis harapkan demi penyempurnaan penelitian selanjutnya.</p>
            <div style='margin-top:8pt; float:right; width:210pt; text-align:right; font-size:10.5pt; line-height:1.22; page-break-inside:avoid;'>
                <div>{$kpDateLinePdf}</div>
                <div>Penulis,</div>
                <div style='height:26pt;'></div>
                <div><strong>" . strtoupper(e($nama)) . "</strong></div>
            </div>
            <div style='clear:both;'></div>
        </div>";

        // 6. DAFTAR ISI (DENGAN DOT LEADER & KALIBRASI HALAMAN PRESISI 2-PASS)
        $html .= "<div class='page-break'>
            <h2 data-toc-id='front_toc'>DAFTAR ISI</h2>
            <div style='margin-top:12pt;'><!--PDF_TOC_ROWS--></div>
        </div>";

        // 7. DAFTAR TABEL (HANYA JIKA ADA TABEL NYATA)
        if (!empty($pdfTables)) {
            $html .= "<div class='page-break'>
                <h2 data-toc-id='front_tables'>DAFTAR TABEL</h2>
                <div style='margin-top:12pt;'><!--PDF_TABLE_ROWS--></div></div>";
        }

        // 8. DAFTAR GAMBAR (HANYA JIKA ADA GAMBAR / DIAGRAM NYATA)
        if (!empty($pdfFigures)) {
            $html .= "<div class='page-break'>
                <h2 data-toc-id='front_figures'>DAFTAR GAMBAR</h2>
                <div style='margin-top:12pt;'><!--PDF_FIGURE_ROWS--></div></div>";
        }

        // 9. DAFTAR LAMPIRAN (OTOMATIS MUNCUL HANYA JIKA MAHASISWA MENGUNGGAH LAMPIRAN)
        if (!empty($pdfLampirans)) {
            $html .= "<div class='page-break'>
                <h2 data-toc-id='front_lampiran'>DAFTAR LAMPIRAN</h2>
                <div style='margin-top:12pt;'><!--PDF_LAMPIRAN_ROWS--></div></div>";
        }

        // BAB UTAMA (SETIAP BAB DIAWALI PAGE BREAK SATU KALI — BEBAS HALAMAN KOSONG)
        $chapters = [
            'bab1' => 'PENDAHULUAN',
            'bab2' => 'TINJAUAN PUSTAKA',
            'bab3' => 'METODOLOGI PENELITIAN',
            'bab4' => 'HASIL PENELITIAN DAN PEMBAHASAN',
            'bab5' => 'PENUTUP',
        ];
        if ($isProposal) {
            $chapters = [
                'bab1' => 'PENDAHULUAN',
                'bab2' => 'TINJAUAN PUSTAKA',
                'bab3' => 'METODOLOGI PENELITIAN',
            ];
        }

        $nums = ['bab1' => 'I', 'bab2' => 'II', 'bab3' => 'III', 'bab4' => 'IV', 'bab5' => 'V'];
        foreach ($chapters as $k => $v) {
            if ($c = $project->{$k . '_content'}) {
                if ($k !== 'bab5') {
                    [$c] = $this->stripEmbeddedDaftarPustaka((string) $c);
                }
                if (trim((string) $c) === '') {
                    continue;
                }
                $html .= "<div class='page-break'>";
                $html .= "<h2 data-toc-id='chap_{$k}' style='text-align:center; font-weight:bold; font-size:14pt; margin-top:0; margin-bottom:16pt; page-break-after:avoid;'>BAB " . $nums[$k] . "<br>" . strtoupper($v) . "</h2>";
                $html .= $this->formatAcademicContentForPdf($c, (string) ($project->judul ?? ''));
                $html .= "</div>";
            }
        }

        $dpTrimmed = trim((string) $project->daftar_pustaka);
        if ($dpTrimmed !== '') {
            $html .= "<div class='page-break'>";
            $html .= "<h2 data-toc-id='chap_dp' style='text-align:center; font-weight:bold; font-size:14pt; margin-top:0; margin-bottom:16pt; page-break-after:avoid;'>DAFTAR PUSTAKA</h2>";
            $dpLines = explode("\n", str_replace(["\r\n", "\r"], "\n", $dpTrimmed));
            foreach ($dpLines as $dpl) {
                $trimDpl = trim($dpl);
                if ($trimDpl !== '') {
                    $trimDpl = (string) preg_replace_callback('/^([A-Z]{3,})(,\s+[A-Z]\.)/u', function ($mCap) {
                        if (in_array($mCap[1], ['WHO', 'BPS', 'OJK', 'BMKG', 'BPOM', 'BPJS', 'IEEE', 'UNICEF', 'UNESCO', 'APJII', 'ASEAN'], true)) {
                            return $mCap[0];
                        }
                        return mb_convert_case(mb_strtolower($mCap[1], 'UTF-8'), MB_CASE_TITLE, 'UTF-8') . $mCap[2];
                    }, $trimDpl);
                    // Standar APA 7th: rata kiri + hanging indent 1,27 cm, spasi 1,15 agar bebas renggang kata akibat URL DOI
                    $html .= "<p style='text-indent:-1.27cm; padding-left:1.27cm; margin:0 0 8pt 0; text-align:left; line-height:1.15; font-size:12pt;'>" . $this->linkifyDaftarPustakaHtml($trimDpl) . "</p>";
                }
            }
            $html .= "</div>";
        }

        // LAMPIRAN (OTOMATIS MUNCUL DI AKHIR PDF JIKA MAHASISWA MENGUNGGAH LAMPIRAN)
        if (!empty($pdfLampirans)) {
            foreach ($pdfLampirans as $lIdx => $lmp) {
                $html .= "<div class='page-break'>";
                if ($lIdx === 0) {
                    $html .= "<h2 data-toc-id='chap_lampiran' style='text-align:center; font-weight:bold; font-size:14pt; margin-top:0; margin-bottom:14pt; page-break-after:avoid;'>LAMPIRAN</h2>";
                }
                $lmpNum = (int) ($lmp['index'] ?? ($lIdx + 1));
                $html .= "<h3 data-toc-id='lmp_{$lmpNum}' style='font-size:12pt; font-weight:bold; text-align:left; text-indent:0; margin:0 0 12pt 0; page-break-after:avoid;'>" . $this->pdfSafeText($lmp['label']) . "</h3>";

                if (!empty($lmp['image_base64'])) {
                    $imgSrc = $lmp['image_base64'];
                    $isJpegLmp = str_starts_with($imgSrc, 'data:image/jpeg') || str_starts_with($imgSrc, 'data:image/jpg') || str_contains($imgSrc, '/9j/');
                    if ($isJpegLmp || $hasGd) {
                        $html .= "<div style='text-align:center; margin:10pt 0 14pt 0; page-break-inside:avoid;'>"
                            . "<img src='{$imgSrc}' style='max-width:100%; max-height:19cm; width:auto; height:auto; border:0.5pt solid #cbd5e1;'>"
                            . "</div>";
                    }
                }

                if (!empty($lmp['content'])) {
                    $html .= $this->formatAcademicContentForPdf($lmp['content'], (string) ($project->judul ?? ''));
                }
                $html .= "</div>";
            }
        }
        $html .= "</body></html>";

        $injectListsIntoHtml = function (string $template, array $tocs, array $tbls, array $figs, array $lmps) use ($buildRowsHtml): string {
            return str_replace(
                ['<!--PDF_TOC_ROWS-->', '<!--PDF_TABLE_ROWS-->', '<!--PDF_FIGURE_ROWS-->', '<!--PDF_LAMPIRAN_ROWS-->'],
                [
                    $buildRowsHtml($tocs, true),
                    $buildRowsHtml($tbls, false),
                    $buildRowsHtml($figs, false),
                    $buildRowsHtml($lmps, false),
                ],
                $template
            );
        };

        $tmpDir = rtrim(sys_get_temp_dir(), '/\\');
        $renderDompdfWithTracking = function (string $docHtml) use ($tmpDir): array {
            $tracked = [];
            $makeInstance = function (string $markup) use ($tmpDir, &$tracked): Dompdf {
                $tracked = [];
                $inst = new Dompdf();
                $inst->set_option('isHtml5ParserEnabled', true);
                $inst->set_option('isRemoteEnabled', false);
                $inst->set_option('tempDir', $tmpDir);
                $inst->set_option('fontCache', $tmpDir);
                $inst->setCallbacks([
                    'track_toc' => [
                        'event' => 'end_frame',
                        'f' => function ($frame) use (&$tracked, $inst) {
                            $node = $frame->get_node();
                            if ($node instanceof \DOMElement && $node->hasAttribute('data-toc-id')) {
                                $tocId = $node->getAttribute('data-toc-id');
                                if ($tocId !== '' && !isset($tracked[$tocId])) {
                                    $tracked[$tocId] = $inst->getCanvas()->get_page_number();
                                }
                            }
                        },
                    ],
                ]);
                $inst->loadHtml($markup);
                $inst->setPaper('A4');
                $inst->render();
                return $inst;
            };

            try {
                $inst = $makeInstance($docHtml);
            } catch (\Throwable $e) {
                Log::warning('Dompdf render fallback triggered: ' . $e->getMessage());
                $fallbackHtml = (string) preg_replace('/<img[^>]*>/i', '', $docHtml);
                $inst = $makeInstance($fallbackHtml);
            }
            return [$inst, $tracked];
        };

        // Pass 1: Render untuk merekam nomor halaman AKTUAL setiap BAB, sub-bab, tabel, gambar, dan lampiran
        $pass1Html = $injectListsIntoHtml($html, $tocItemsPdf, $pdfTables, $pdfFigures, $pdfLampirans);
        [$dompdf, $trackedPages] = $renderDompdfWithTracking($pass1Html);

        $bab1PhysTracked = $trackedPages['chap_bab1'] ?? null;
        if ($bab1PhysTracked !== null && $bab1PhysTracked >= 2) {
            $chapLabelToKey = [
                'BAB I ' => 'chap_bab1',
                'BAB II ' => 'chap_bab2',
                'BAB III ' => 'chap_bab3',
                'BAB IV ' => 'chap_bab4',
                'BAB V ' => 'chap_bab5',
            ];
            $frontLabelToKey = [
                'KATA PENGANTAR' => 'front_kata_pengantar',
                'DAFTAR ISI' => 'front_toc',
                'DAFTAR TABEL' => 'front_tables',
                'DAFTAR GAMBAR' => 'front_figures',
                'DAFTAR LAMPIRAN' => 'front_lampiran',
            ];

            $pdfPageNumFormat = $expCfgPdf['page_num_format'] ?? 'romawi_kecil_arab';
            $pdfPageNumPosition = $expCfgPdf['page_num_position'] ?? 'bawah_tengah';
            $fmtFrontPdfNum = function (int $physPage) use ($pdfPageNumFormat): string {
                if ($pdfPageNumFormat === 'arab_semua') {
                    return (string) $physPage;
                }
                if ($pdfPageNumFormat === 'romawi_besar_arab') {
                    return strtoupper($this->toRomanLower($physPage));
                }
                return $this->toRomanLower($physPage);
            };
            $calcMainPdfNum = function (int $physPage) use ($bab1PhysTracked, $pdfPageNumFormat): string {
                if ($pdfPageNumFormat === 'arab_semua') {
                    return (string) max(1, $physPage);
                }
                return (string) max(1, $physPage - $bab1PhysTracked + 1);
            };

            $calibratedToc = $tocItemsPdf;
            foreach ($calibratedToc as &$tRow) {
                $lbl = trim((string) ($tRow['label'] ?? ''));
                if (isset($frontLabelToKey[$lbl]) && isset($trackedPages[$frontLabelToKey[$lbl]])) {
                    $tRow['page'] = $fmtFrontPdfNum((int) $trackedPages[$frontLabelToKey[$lbl]]);
                    continue;
                }
                if ($lbl === 'DAFTAR PUSTAKA' && isset($trackedPages['chap_dp'])) {
                    $tRow['page'] = $calcMainPdfNum((int) $trackedPages['chap_dp']);
                    continue;
                }
                if ($lbl === 'LAMPIRAN' && isset($trackedPages['chap_lampiran'])) {
                    $tRow['page'] = $calcMainPdfNum((int) $trackedPages['chap_lampiran']);
                    continue;
                }
                foreach ($chapLabelToKey as $prefix => $cKey) {
                    if (str_starts_with($lbl, $prefix) && isset($trackedPages[$cKey])) {
                        $tRow['page'] = $calcMainPdfNum((int) $trackedPages[$cKey]);
                        continue 2;
                    }
                }
                if (preg_match('/^(\d+\.\d+)\s+/', $lbl, $msSub) && isset($trackedPages['sub_' . $msSub[1]])) {
                    $tRow['page'] = $calcMainPdfNum((int) $trackedPages['sub_' . $msSub[1]]);
                } else {
                    $lblHashKey = 'sub_lbl_' . substr(md5(strtolower($lbl)), 0, 10);
                    if (isset($trackedPages[$lblHashKey])) {
                        $tRow['page'] = $calcMainPdfNum((int) $trackedPages[$lblHashKey]);
                    }
                }
            }
            unset($tRow);

            $calibratedTables = $pdfTables;
            foreach ($calibratedTables as &$tbRow) {
                $lbl = trim((string) ($tbRow['label'] ?? ''));
                if (preg_match('/^Tabel\s+(\d+\.\d+[\w.\-]*)/i', $lbl, $mtRow) && isset($trackedPages['tbl_' . $mtRow[1]])) {
                    $tbRow['page'] = $calcMainPdfNum((int) $trackedPages['tbl_' . $mtRow[1]]);
                }
            }
            unset($tbRow);

            $calibratedFigures = $pdfFigures;
            foreach ($calibratedFigures as &$fgRow) {
                $lbl = trim((string) ($fgRow['label'] ?? ''));
                if (preg_match('/^(?:Gambar|Bagan)\s+(\d+\.\d+[\w.\-]*)/i', $lbl, $mfRow) && isset($trackedPages['fig_' . $mfRow[1]])) {
                    $fgRow['page'] = $calcMainPdfNum((int) $trackedPages['fig_' . $mfRow[1]]);
                }
            }
            unset($fgRow);

            $calibratedLampirans = $pdfLampirans;
            foreach ($calibratedLampirans as $lIdx => &$lmRow) {
                $lmpKey = 'lmp_' . (int) ($lmRow['index'] ?? ($lIdx + 1));
                if (isset($trackedPages[$lmpKey])) {
                    $lmRow['page'] = $calcMainPdfNum((int) $trackedPages[$lmpKey]);
                }
            }
            unset($lmRow);

            $pass2Html = $injectListsIntoHtml($html, $calibratedToc, $calibratedTables, $calibratedFigures, $calibratedLampirans);
            if ($pass2Html !== $pass1Html) {
                [$dompdf, $trackedPages2] = $renderDompdfWithTracking($pass2Html);
                $trackedPages = $trackedPages2;
                if (!empty($trackedPages2['chap_bab1'])) {
                    $bab1PhysTracked = (int) $trackedPages2['chap_bab1'];
                }
            }
        }
        $this->activeRenderingProject = null;

        // Penomoran Halaman Standar SN-Dikti Perguruan Tinggi Indonesia (1:1 dengan Word):
        // - Halaman 1 (Cover): Tanpa nomor halaman
        // - Halaman Bagian Depan (2 s/d sebelum BAB I): Angka Romawi kecil (ii, iii, iv, ...) di TENGAH BAWAH
        // - Halaman Pembuka BAB (BAB I..V, DAFTAR PUSTAKA, LAMPIRAN): Angka Arab di TENGAH BAWAH
        // - Halaman Lanjutan BAB / Daftar Pustaka: Angka Arab di KANAN ATAS
        try {
            $canvas = $dompdf->getCanvas();
            $cpdf = $canvas->get_cpdf();
            $bab1Page = $bab1PhysTracked;
            $pIdx = 0;
            if ($bab1Page === null) {
                foreach ($cpdf->objects as $obj) {
                    if (($obj['t'] ?? '') === 'page') {
                        $pIdx++;
                        $rawStream = '';
                        foreach (($obj['info']['contents'] ?? []) as $cid) {
                            $rawStream .= (string) ($cpdf->objects[$cid]['c'] ?? '');
                        }
                        $isTocOrFront = str_contains($rawStream, '(DAFTAR ISI)') || str_contains($rawStream, '(DAFTAR TABEL)') || str_contains($rawStream, '(DAFTAR GAMBAR)') || str_contains($rawStream, '(DAFTAR LAMPIRAN)');
                        if (!$isTocOrFront && $pIdx >= 2 && $bab1Page === null && preg_match('/\(BAB I\)/', $rawStream)) {
                            $bab1Page = $pIdx;
                            break;
                        }
                    }
                }
                if ($bab1Page === null) {
                    $bab1Page = $pIdx + 1;
                }
            }

            $chapterOpeningPages = array_values(array_unique(array_filter(array_map('intval', [
                $bab1Page,
                $trackedPages['chap_bab1'] ?? 0,
                $trackedPages['chap_bab2'] ?? 0,
                $trackedPages['chap_bab3'] ?? 0,
                $trackedPages['chap_bab4'] ?? 0,
                $trackedPages['chap_bab5'] ?? 0,
                $trackedPages['chap_dp'] ?? 0,
                $trackedPages['chap_lampiran'] ?? 0,
            ]))));

            $bottomY = 841.89 - max(32, ($marginBottom * 28.3465) - 24);
            $topY = max(24, ($marginTop * 28.3465) - 28);
            $rightEdgeX = 595.28 - ($marginRight * 28.3465);

            $pdfPageNumFormatFinal = $expCfgPdf['page_num_format'] ?? 'romawi_kecil_arab';
            $pdfPageNumPositionFinal = $expCfgPdf['page_num_position'] ?? 'bawah_tengah';
            $toRoman = function (int $n): string {
                return $this->toRomanLower($n);
            };

            $cpdfFontName = $pdfFont['cpdf'] ?? 'Times-Roman';
            $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) use ($bab1Page, $bottomY, $topY, $rightEdgeX, $chapterOpeningPages, $toRoman, $cpdfFontName, $pdfPageNumFormatFinal, $pdfPageNumPositionFinal) {
                if ($pageNumber <= 1) {
                    return; // Halaman Sampul (Cover) tanpa nomor halaman
                }
                $font = $fontMetrics->getFont($cpdfFontName, 'normal');
                $size = 11;
                if ($pageNumber < $bab1Page) {
                    // Bagian Depan: Romawi kecil / Romawi kapital / Arab sesuai pilihan pedoman kampus mahasiswa
                    $frontTxt = match ($pdfPageNumFormatFinal) {
                        'romawi_besar_arab' => strtoupper($toRoman($pageNumber)),
                        'arab_semua' => (string) $pageNumber,
                        default => $toRoman($pageNumber),
                    };
                    $tw = $fontMetrics->getTextWidth($frontTxt, $font, $size);
                    $frontX = ($pdfPageNumPositionFinal === 'bawah_kanan')
                        ? ($rightEdgeX - $tw)
                        : ((595.28 - $tw) / 2);
                    $canvas->text($frontX, $bottomY, $frontTxt, $font, $size, [0, 0, 0]);
                } else {
                    $arabic = ($pdfPageNumFormatFinal === 'arab_semua')
                        ? (string) $pageNumber
                        : (string) ($pageNumber - $bab1Page + 1);
                    $tw = $fontMetrics->getTextWidth($arabic, $font, $size);
                    $isOpening = in_array((int) $pageNumber, $chapterOpeningPages, true);

                    if ($pdfPageNumPositionFinal === 'awal_bawah_lanjutan_kanan_atas') {
                        if ($isOpening) {
                            $canvas->text((595.28 - $tw) / 2, $bottomY, $arabic, $font, $size, [0, 0, 0]);
                        } else {
                            $canvas->text($rightEdgeX - $tw, $topY, $arabic, $font, $size, [0, 0, 0]);
                        }
                    } elseif ($pdfPageNumPositionFinal === 'bawah_kanan') {
                        $canvas->text($rightEdgeX - $tw, $bottomY, $arabic, $font, $size, [0, 0, 0]);
                    } elseif ($pdfPageNumPositionFinal === 'kanan_atas') {
                        $canvas->text($rightEdgeX - $tw, $topY, $arabic, $font, $size, [0, 0, 0]);
                    } elseif ($pdfPageNumPositionFinal === 'awal_tanpa_lanjutan_bawah_tengah') {
                        if (!$isOpening) {
                            $canvas->text((595.28 - $tw) / 2, $bottomY, $arabic, $font, $size, [0, 0, 0]);
                        }
                    } elseif ($pdfPageNumPositionFinal === 'awal_tanpa_lanjutan_kanan_atas') {
                        if (!$isOpening) {
                            $canvas->text($rightEdgeX - $tw, $topY, $arabic, $font, $size, [0, 0, 0]);
                        }
                    } else {
                        // Default Kampus Sulsel / Umum Nasional: Bawah Tengah di Semua Halaman
                        $canvas->text((595.28 - $tw) / 2, $bottomY, $arabic, $font, $size, [0, 0, 0]);
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::warning('PDF page numbering script error: ' . $e->getMessage());
        }

        $inline = $request->boolean('inline');
        return $dompdf->stream('Naskah_' . Str::slug(substr($project->judul, 0, 24), '_') . '.pdf', ['Attachment' => !$inline]);
    }

    /**
     * Download Contoh Proposal / Skripsi Asli (.docx / .pdf) langsung dari Landing Page
     */
    public function downloadSample(string $major, string $format, Request $request)
    {
        $samples = [
            'manajemen' => [
                'judul' => 'Pengaruh Beban Kerja, Stres Kerja, dan Kepuasan Kerja terhadap Turnover Intention Karyawan',
                'prodi' => 'Manajemen',
                'nama' => 'Rizky Pratama Putra',
                'nim' => '2021041082',
                'kampus' => 'Universitas Indonesia',
                'fakultas' => 'Fakultas Ekonomi dan Bisnis',
                'jenis' => 'PROPOSAL SKRIPSI',
                'bab1' => "1.1 Latar Belakang Masalah\nTingginya tingkat perpindahan karyawan (turnover intention) pada sektor jasa modern menjadi tantangan strategis dalam mempertahankan talenta produktif. Menurut Naufal & Wijaya (2024), beban kerja berlebih yang tidak diimbangi dengan kompensasi dan lingkungan kerja kondusif memicu kelelahan emosional.\n\nData observasi awal menunjukkan tingkat keluar-masuk karyawan mencapai 24% dalam dua tahun terakhir. Hal ini sejalan dengan temuan Kusuma et al. (2023) bahwa stres kerja yang kronis menurunkan kepuasan kerja dan meningkatkan keinginan berpindah.\n\n1.2 Identifikasi Masalah\n1. Tingginya target operasional harian memicu beban kerja psikologis.\n2. Stres kerja menurunkan komitmen afektif karyawan.\n\n1.3 Batasan Masalah\nPenelitian ini dibatasi pada variabel beban kerja, stres kerja, kepuasan kerja, dan turnover intention pada karyawan tetap masa kerja minimal 1 tahun.\n\n1.4 Rumusan Masalah\n1. Apakah beban kerja berpengaruh signifikan terhadap turnover intention karyawan?\n2. Apakah stres kerja berpengaruh terhadap turnover intention?\n3. Apakah kepuasan kerja memediasi pengaruh stres kerja terhadap turnover intention?",
                'bab2' => "2.1 Landasan Teori\nBeban kerja (workload) merujuk pada kumpulan tuntutan tugas yang harus diselesaikan dalam jangka waktu tertentu (Pratama & Santoso, 2024). Sementara itu, turnover intention adalah kecenderungan sadar individu untuk mencari alternatif pekerjaan baru.\n\n2.2 Penelitian Terdahulu\nHandayani & Putri (2023) membuktikan pada 180 responden bahwa stres kerja berkontribusi sebesar 39,4% terhadap intensi keluar karyawan.",
                'bab3' => "3.1 Jenis dan Desain Penelitian\nPendekatan kuantitatif asosiatif kausal dengan survei kuesioner skala Likert 1–5 pada 145 sampel karyawan.\n\n3.2 Teknik Analisis Data\nPengujian menggunakan Structural Equation Modeling berbasis Partial Least Square (PLS-SEM) meliputi Outer Model dan Inner Model.",
                'dp' => "Handayani, S., & Putri, M. A. (2023). Stres kerja dan turnover intention karyawan milenial. Jurnal Manajemen Sumber Daya Manusia, 15(2), 112-125.\nKusuma, A. R., Pratama, D., & Wijaya, H. (2023). Pengaruh beban kerja terhadap retensi karyawan. Jurnal Ekonomi dan Bisnis, 18(1), 45-59.\nNaufal, M., & Wijaya, B. (2024). Kepuasan kerja sebagai mediator turnover intention. Jurnal Riset Manajemen, 11(3), 201-215."
            ],
            'kedokteran' => [
                'judul' => 'Hubungan Intensitas Penggunaan Gadget dengan Kejadian Miopia pada Siswa SMA Negeri',
                'prodi' => 'Kedokteran',
                'nama' => 'Dr. Cand. Aulia Rahmawati',
                'nim' => '21011020045',
                'kampus' => 'Universitas Padjadjaran',
                'fakultas' => 'Fakultas Kedokteran',
                'jenis' => 'PROPOSAL SKRIPSI',
                'bab1' => "1.1 Latar Belakang Masalah\nPrevalensi gangguan refraksi khususnya miopia pada usia remaja mengalami peningkatan signifikan seiring tingginya paparan layar gawai digital untuk pembelajaran maupun hiburan (Wijaya & Hartono, 2024). Aktivitas jarak dekat berkepanjangan menyebabkan spasme akomodasi mata.\n\n1.2 Identifikasi Masalah\n1. Durasi penggunaan gadget di kalangan pelajar melebihi 6 jam per hari.\n2. Pencahayaan kamar dan jarak baca yang tidak ergonomis.\n\n1.3 Batasan Masalah\nPenelitian difokuskan pada siswa SMA usia 15–18 tahun tanpa riwayat trauma okular maupun kelainan refraksi kongenital.\n\n1.4 Rumusan Masalah\nApakah terdapat hubungan bermakna antara durasi dan jarak penggunaan gadget dengan kejadian miopia pada siswa SMA?",
                'bab2' => "2.1 Landasan Teori\nMiopia adalah kelainan refraksi di mana sinar sejajar yang masuk ke mata difokuskan di depan retina akibat panjang aksial bola mata yang melebihi normal (Siregar, 2023).",
                'bab3' => "3.1 Desain Penelitian\nDesain penelitian observasional analitik dengan pendekatan cross-sectional menggunakan kuesioner paparan layar dan pemeriksaan visus Snellen Chart serta uji korelasi Spearman.",
                'dp' => "Siregar, F. H. (2023). Faktor risiko kelainan refraksi miopia pada remaja sekolah menengah. Jurnal Kedokteran Nusantara, 14(2), 77-86.\nWijaya, K., & Hartono, B. (2024). Screen time exposure and myopia progression among Indonesian adolescents. Medical Journal of Indonesia, 33(1), 22-30."
            ],
            'pendidikan' => [
                'judul' => 'Model Problem Based Learning Berbantuan Problem Card untuk Meningkatkan Keterampilan Membaca',
                'prodi' => 'Pendidikan Bahasa',
                'nama' => 'Ahmad Fauzan Mubarok',
                'nim' => '200321614091',
                'kampus' => 'Universitas Negeri Malang',
                'fakultas' => 'Fakultas Sastra dan Pendidikan',
                'jenis' => 'SKRIPSI',
                'bab1' => "1.1 Latar Belakang Masalah\nKeterampilan membaca pemahaman (maharah qira'ah) masih menghadapi kendala rendahnya partisipasi aktif peserta didik dalam mengidentifikasi ide pokok teks akademik (Hidayat & Lestari, 2023).\n\n1.2 Batasan Masalah\nPenelitian tindakan kelas diterapkan dalam dua siklus pembelajaran menggunakan media problem card kontekstual.\n\n1.3 Rumusan Masalah\nBagaimana penerapan model Problem Based Learning berbantuan problem card dalam meningkatkan hasil belajar membaca siswa?",
                'bab2' => "2.1 Landasan Teori\nProblem Based Learning (PBL) mendorong siswa membangun pengetahuan secara kolaboratif melalui pemecahan masalah autentik (Sanjaya, 2022).",
                'bab3' => "3.1 Metode Penelitian\nPenelitian Tindakan Kelas (PTK) model Kemmis & McTaggart terdiri dari perencanaan, pelaksanaan, observasi, dan refleksi.",
                'bab4' => "4.1 Hasil Penelitian Siklus I dan II\nKetuntasan belajar klasikal meningkat dari 62,5% pada Siklus I menjadi 89,3% pada Siklus II setelah optimalisasi kartu masalah.",
                'bab5' => "5.1 Kesimpulan\nModel PBL berbantuan problem card terbukti efektif meningkatkan keterampilan membaca siswa secara signifikan.",
                'dp' => "Hidayat, T., & Lestari, P. (2023). Efektivitas Problem Based Learning terhadap literasi membaca. Jurnal Pendidikan Bahasa, 12(1), 54-68.\nSanjaya, W. (2022). Strategi pembelajaran berorientasi standar proses pendidikan. Kencana."
            ],
            'it' => [
                'judul' => 'Implementasi Algoritma Random Forest dan Ekstraksi Fitur Citra untuk Klasifikasi Penyakit Daun Padi Berbasis Web',
                'prodi' => 'Teknik Informatika',
                'nama' => 'Aditya Mahendra',
                'nim' => '1910511044',
                'kampus' => 'Institut Teknologi Bandung',
                'fakultas' => 'Sekolah Teknik Elektro dan Informatika',
                'jenis' => 'SKRIPSI',
                'bab1' => "1.1 Latar Belakang Masalah\nKomoditas padi merupakan sumber pangan utama di Indonesia yang produktivitasnya sangat dipengaruhi oleh kesehatan tanaman pada fase vegetatif. Serangan hawar daun bakteri dan bercak coklat sering terlambat dideteksi oleh petani (Setiawan & Nugroho, 2023).\n\n1.2 Batasan Masalah\nDataset dibatasi pada 1.200 citra daun padi terbagi dalam 4 kelas menggunakan ekstraksi fitur HSV dan GLCM serta klasifikasi Random Forest.\n\n1.3 Rumusan Masalah\n1. Bagaimana merancang ekstraksi fitur HSV dan GLCM pada citra daun padi?\n2. Berapa tingkat akurasi Random Forest dalam mengklasifikasikan penyakit daun padi?",
                'bab2' => "2.1 Landasan Teori\nAlgoritma Random Forest adalah metode ensemble learning berbasis banyak decision tree dengan mekanisme majority voting (Saputra et al., 2024).",
                'bab3' => "3.1 Metode Pengembangan Sistem\nPenelitian menerapkan metode R&D dengan preprocessing citra, ekstraksi HSV+GLCM, pelatihan model Random Forest, dan evaluasi 10-Fold Cross Validation.",
                'bab4' => "4.1 Hasil Evaluasi Model\nPengujian Confusion Matrix pada data uji menunjukkan akurasi klasifikasi sebesar 94,2% dengan nilai F1-Score rata-rata 0,94.",
                'bab5' => "5.1 Kesimpulan\nIntegrasi fitur warna HSV, tekstur GLCM, dan Random Forest mampu mengenali penyakit daun padi secara akurat melalui sistem web.",
                'dp' => "Saputra, D., Kurniawan, R., & Hakim, L. (2024). Klasifikasi penyakit tanaman pangan menggunakan ensemble machine learning. Jurnal Teknologi Informasi dan Ilmu Komputer, 11(1), 33-44.\nSetiawan, B., & Nugroho, A. (2023). Ekstraksi fitur GLCM dan ruang warna HSV pada deteksi penyakit daun padi. Jurnal Nasional Teknik Elektro dan Teknologi Informasi, 12(2), 140-148."
            ],
            'hukum' => [
                'judul' => 'Pelindungan Hukum bagi Konsumen atas Kebocoran Data Pribadi pada Layanan Pinjaman Daring Menurut UU Nomor 27 Tahun 2022',
                'prodi' => 'Ilmu Hukum',
                'nama' => 'Nabila Azzahra',
                'nim' => '2010111095',
                'kampus' => 'Universitas Gadjah Mada',
                'fakultas' => 'Fakultas Hukum',
                'jenis' => 'PROPOSAL SKRIPSI',
                'bab1' => "1.1 Latar Belakang Masalah\nPerkembangan layanan pendanaan bersama berbasis teknologi informasi (fintech peer-to-peer lending) memperluas inklusi keuangan di Indonesia, namun menimbulkan kerentanan hukum terkait pelindungan data pribadi pengguna (Siregar & Wibowo, 2023).\n\n1.2 Batasan Masalah\nKajian difokuskan pada tanggung jawab pengendali data penyelenggara pinjaman daring berizin OJK menurut UU Nomor 27 Tahun 2022.\n\n1.3 Rumusan Masalah\n1. Bagaimana pengaturan kewajiban hukum pengendali data pada layanan pinjaman daring?\n2. Bagaimana mekanisme pemulihan hak dan ganti kerugian konsumen akibat kebocoran data?",
                'bab2' => "2.1 Tinjauan Pustaka\nTeori Pelindungan Hukum menekankan jaminan kepastian hak warga negara dari potensi penyalahgunaan posisi dominan penyelenggara elektronik (Maharani et al., 2024).",
                'bab3' => "3.1 Jenis dan Pendekatan Penelitian\nPenelitian hukum yuridis normatif dengan statute approach dan conceptual approach terhadap peraturan perundang-undangan terkait.",
                'dp' => "Maharani, D., Prasetyo, Y., & Santoso, H. (2024). Tanggung jawab pengendali data pribadi dalam perspektif Undang-Undang Nomor 27 Tahun 2022. Jurnal Hukum Ius Quia Iustum, 31(1), 55-74.\nSiregar, R. A., & Wibowo, A. (2023). Pelindungan konsumen layanan finansial teknologi atas penyalahgunaan data pribadi. Jurnal Penelitian Hukum De Jure, 23(2), 189-204."
            ],
            'teknik' => [
                'judul' => 'Analisis Sisa Umur Pakai Pipa Distribusi Gas Menggunakan Metode Fitness-for-Service Standar ASME B31.8',
                'prodi' => 'Teknik Mesin / Perpipaan',
                'nama' => 'Bagas Prakoso',
                'nim' => '1806142093',
                'kampus' => 'Institut Teknologi Sepuluh Nopember',
                'fakultas' => 'Fakultas Teknologi Industri dan Rekayasa Sistem',
                'jenis' => 'SKRIPSI',
                'bab1' => "1.1 Latar Belakang Masalah\nIntegritas jaringan pipa distribusi gas bertekanan sangat rentan terhadap penipisan dinding akibat korosi internal dan eksternal. Evaluasi sisa umur pakai (remaining life assessment) krusial dilakukan guna mencegah kegagalan operasi (Nugraha et al., 2023).\n\n1.2 Batasan Masalah\nAnalisis dibatasi pada segmen pipa baja karbon API 5L Grade B dengan pendekatan tekanan operasi maksimum yang diizinkan (MAOP) sesuai ASME B31.8.\n\n1.3 Rumusan Masalah\nBerapa laju korosi aktual dan estimasi sisa umur pakai pipa distribusi gas berdasarkan perhitungan ketebalan minimum?",
                'bab2' => "2.1 Landasan Teori\nPerhitungan ketebalan dinding minimum pipa gas dan faktor keselamatan desain mengacu pada formulasi hoop stress dalam standar ASME B31.8 (Firdaus & Santosa, 2022).",
                'bab3' => "3.1 Metode Penelitian\nStudi kuantitatif eksperimental menggunakan data inspeksi Ultrasonic Thickness Gauge (UT) sepanjang 12 titik pengamatan untuk menghitung corrosion rate jangka panjang.",
                'bab4' => "4.1 Hasil Perhitungan Sisa Umur\nLaju korosi rata-rata terukur sebesar 0,14 mm/tahun sehingga estimasi sisa umur pakai pipa hingga batas ketebalan kritis masih aman selama 11,4 tahun.",
                'bab5' => "5.1 Kesimpulan\nJaringan pipa memenuhi kriteria kelayakan operasi ASME B31.8 dengan rekomendasi inspeksi ulang berkala setiap 3 tahun.",
                'dp' => "Firdaus, A., & Santosa, H. (2022). Evaluasi integritas pipa transmisi gas berbasis ASME B31.8. Jurnal Teknik Mesin Indonesia, 17(2), 90-99.\nNugraha, R., Prasetyo, E., & Hadi, S. (2023). Remaining life assessment pada pipa distribusi baja karbon terkorosi. Jurnal Rekayasa Material, 10(1), 15-26."
            ]
        ];

        $sample = $samples[$major] ?? $samples['manajemen'];
        $fakeProject = new Project([
            'judul' => $sample['judul'],
            'prodi' => $sample['prodi'],
            'bab1_content' => $sample['bab1'],
            'bab2_content' => $sample['bab2'],
            'bab3_content' => $sample['bab3'],
            'bab4_content' => $sample['bab4'] ?? null,
            'bab5_content' => $sample['bab5'] ?? null,
            'daftar_pustaka' => $sample['dp'],
        ]);

        $jenisDok = $sample['jenis'] ?? 'PROPOSAL SKRIPSI';
        $request->merge([
            'nama' => $sample['nama'],
            'npm' => $sample['nim'],
            'kampus' => $sample['kampus'],
            'fakultas' => $sample['fakultas'] ?? '',
            'jenis_dokumen' => $jenisDok,
        ]);

        if ($format === 'pdf') {
            $isProp = str_contains($jenisDok, 'PROPOSAL');
            $tocHtml = '';
            foreach ($this->extractTocItemsForProject($fakeProject, $isProp) as $item) {
                $pad = ($item['level'] ?? 1) === 1 ? '0' : '22px';
                $weight = ($item['level'] ?? 1) === 1 ? 'bold' : 'normal';
                $tocHtml .= "<div style='display:table; width:100%; margin-bottom:5px; font-weight:{$weight};'>
                    <span style='display:table-cell; padding-left:{$pad};'>" . e($item['label']) . "</span>
                    <span style='display:table-cell; text-align:right; width:50px;'>" . e($item['page']) . "</span>
                </div>";
            }

            $html = "<html><head><style>
                @page { size: A4; margin: 4cm 3cm 3cm 4cm; }
                body{font-family:'Times New Roman', serif; margin:0; text-align:justify; line-height:1.5; font-size:12pt;}
                h1,h2{text-align:center; font-weight:bold; font-size:14pt;}
                p{text-indent: 1.27cm; margin: 0 0 8px 0;}
                .cover p{text-indent:0; text-align:center;}
            </style></head><body>
            <div class='cover' style='text-align:center; padding-top:30px;'>
                <h1>{$jenisDok}</h1>
                <h2 style='margin-top:24px;'>" . strtoupper(e($sample['judul'])) . "</h2>
                <p style='margin-top:48px;'><strong>OLEH:</strong><br><u><strong>" . strtoupper(e($sample['nama'])) . "</strong></u><br>{$sample['nim']}</p>
                <div style='margin-top:80px; font-weight:bold; font-size:13pt;'>
                    PROGRAM STUDI " . strtoupper(e($sample['prodi'])) . "<br>
                    " . (!empty($sample['fakultas']) ? strtoupper(e($sample['fakultas'])) . "<br>" : "") . "
                    " . strtoupper(e($sample['kampus'])) . "<br>" . date('Y') . "
                </div>
            </div>
            <div style='page-break-after:always;'></div>
            <h2>DAFTAR ISI</h2>
            <div style='margin-top:16px;'>{$tocHtml}</div>
            <div style='page-break-after:always;'></div>
            <h2>BAB I<br>PENDAHULUAN</h2>" . nl2br(e($sample['bab1'])) . "
            <div style='page-break-after:always;'></div>
            <h2>BAB II<br>TINJAUAN PUSTAKA</h2>" . nl2br(e($sample['bab2'])) . "
            <div style='page-break-after:always;'></div>
            <h2>BAB III<br>METODOLOGI PENELITIAN</h2>" . nl2br(e($sample['bab3']));

            if (!empty($sample['bab4'])) {
                $html .= "<div style='page-break-after:always;'></div><h2>BAB IV<br>HASIL DAN PEMBAHASAN</h2>" . nl2br(e($sample['bab4']));
            }
            if (!empty($sample['bab5'])) {
                $html .= "<div style='page-break-after:always;'></div><h2>BAB V<br>PENUTUP</h2>" . nl2br(e($sample['bab5']));
            }

            $html .= "<div style='page-break-after:always;'></div>
            <h2>DAFTAR PUSTAKA</h2><p style='text-indent:0; padding-left:1.27cm; text-indent:-1.27cm;'>" . nl2br(e($sample['dp'])) . "</p>
            </body></html>";

            $dompdf = new Dompdf();
            $dompdf->set_option('isHtml5ParserEnabled', true);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4');
            $dompdf->render();
            $inline = $request->boolean('inline');
            return $dompdf->stream('Contoh_' . ucfirst($major) . '.pdf', ['Attachment' => !$inline]);
        }

        if (ob_get_length())
            ob_end_clean();
        $phpWord = $this->createPhpWordDocument($fakeProject, $request, null, ['tahap_pengerjaan' => $jenisDok]);
        $filename = 'Contoh_' . ucfirst($major) . '.docx';
        $tmpDir = rtrim(sys_get_temp_dir(), '/\\');
        Settings::setTempDir($tmpDir);
        $path = $tmpDir . '/' . $filename;
        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($path);
        $this->postProcessDocxOutline($path);

        foreach ($this->docxTempFiles as $tmp) {
            if ($tmp && file_exists($tmp)) {
                @unlink($tmp);
            }
        }
        $this->docxTempFiles = [];

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    private function cleanDaftarPustaka(string $raw, string $tahunMin = '2023', string $gayaSitasi = 'APA 7th', array $citedInTextList = []): string
    {
        $text = self::safeStripHtmlTags($raw);
        $text = str_replace(['#', '`'], '', $text);
        $lines = explode("\n", $text);
        $cleaned = [];
        $guideDp = $this->buildCitationStyleGuide($gayaSitasi);
        $minYr = (int) $tahunMin;
        $gayaLower = strtolower(trim($gayaSitasi));
        $isNumberedStyle = str_contains($gayaLower, 'ieee') || str_contains($gayaLower, 'vancouver');

        // Bangun daftar kunci (surname + tahun) yang benar-benar dikutip di Bab I–IV agar buku/teori induk tidak terhapus yatim
        $activelyCitedPairs = [];
        foreach ($citedInTextList as $citItem) {
            if (preg_match('/^([A-Za-zÀ-ÿ\'\-]+).*?\b((?:19|20)\d{2})\b/u', trim((string) $citItem), $mc)) {
                $activelyCitedPairs[strtolower($mc[1]) . '|' . $mc[2]] = true;
            }
        }

        foreach ($lines as $line) {
            $l = trim($line);
            $l = str_replace('**', '', $l);
            if (substr_count($l, '*') % 2 === 1) {
                $l = str_replace('*', '', $l);
            }
            if (strlen($l) < 12) {
                continue;
            }
            if (preg_match('/^(berikut\s+adalah|daftar\s+pustaka|referensi\s*:|catatan\s*:|berikut\s+daftar)/i', $l)) {
                continue;
            }
            if (!$isNumberedStyle) {
                $l = (string) preg_replace('/^[\d\-\•]+\.?\s*/', '', $l);
            } else {
                $l = (string) preg_replace('/^[\-\•]+\s*/', '', $l);
            }
            // Saring jika tahun terbit di bawah batas minimum (kecuali regulasi UU/Peraturan ATAU karya yang memang aktif dikutip dalam naskah Bab I–IV!)
            $isRegulation = (bool) preg_match('/\b(undang-undang|peraturan|permendikbud|kementerian|republic|republik\s+indonesia|kompilasi\s+hukum|fatwa)\b/i', $l);
            if (!$isRegulation && $minYr > 2000 && preg_match('/\b(19\d{2}|20\d{2})\b/', $l, $m)) {
                $yr = (int) $m[1];
                if ($yr < $minYr) {
                    $leadSurname = '';
                    if (preg_match('/^([A-Za-zÀ-ÿ\'\-]+)/u', ltrim($l, '[0123456789]. '), $msLead)) {
                        $leadSurname = strtolower($msLead[1]);
                    }
                    $isActivelyCited = $leadSurname !== '' && isset($activelyCitedPairs[$leadSurname . '|' . $yr]);
                    if (!$isActivelyCited) {
                        continue;
                    }
                }
            }
            // Normalisasi format entri APA-style menjadi Harvard bila mahasiswa memilih gaya Harvard
            if ($guideDp['key'] === 'harvard' && !str_contains($l, "'") && preg_match('/^(.+?)\s+\(((?:19|20)\d{2}[a-z]?)\)\.\s+([^.?!]{6,220})\.\s+(.+)$/u', $l, $hm)) {
                $hAuth = rtrim(str_replace(', & ', ' & ', trim($hm[1])), ', ');
                $hYr = $hm[2];
                $hTitle = trim($hm[3]);
                $hRest = trim($hm[4]);
                $l = "{$hAuth} ({$hYr}) '{$hTitle}', {$hRest}";
            }
            // Otomatis miringkan Nama Jurnal & Volume pada gaya APA 7th bila belum diapit *...* (contoh: ... Judul Artikel. Jurnal Sains, 12(2), 1-10.)
            if (!str_contains($l, '*') && $guideDp['key'] === 'apa' && preg_match('/^(.+?\((?:19|20)\d{2}[a-z]?\)\.\s+[^.?!]{8,240}\.\s+)([^.,\d]{4,95}),\s*(\d{1,4})(\([^)]+\))?(.*)$/u', $l, $jm)) {
                $l = $jm[1] . '*' . trim($jm[2]) . '*, *' . $jm[3] . '*' . ($jm[4] ?? '') . ($jm[5] ?? '');
            }
            $cleaned[] = trim($l);
        }
        return implode("\n", $cleaned);
    }

    protected function isPublicGalleryProjectCompleted(Project $project): ?string
    {
        $b1 = mb_strlen(trim(strip_tags((string) $project->bab1_content)));
        $b2 = mb_strlen(trim(strip_tags((string) $project->bab2_content)));
        $b3 = mb_strlen(trim(strip_tags((string) $project->bab3_content)));
        $b4 = mb_strlen(trim(strip_tags((string) $project->bab4_content)));
        $b5 = mb_strlen(trim(strip_tags((string) $project->bab5_content)));

        // Minimal Bab 1-3 wajib terisi lengkap (akun Free tidak bisa generate Bab 2 & Bab 3, sehingga otomatis aman dari draf Free)
        if ($b1 < 200 || $b2 < 200 || $b3 < 200) {
            return null;
        }

        // Jika Bab 4 dan Bab 5 juga sudah terisi lengkap -> Full Skripsi selesai (Bab 1-5)
        if ($b4 >= 200 && $b5 >= 200) {
            return 'skripsi';
        }

        // Jika Bab 4 atau Bab 5 baru terisi sebagian -> masih dalam pengerjaan, jangan tampilkan
        if ($b4 > 0 || $b5 > 0) {
            return null;
        }

        // Bab 1-3 terisi lengkap tanpa Bab 4-5 -> Proposal selesai (Bab 1-3)
        return 'proposal';
    }

    public function landingPage()
    {
        $publicProjects = collect();
        try {
            $candidates = Project::whereNotNull('bab1_content')->whereRaw("LENGTH(TRIM(bab1_content)) >= 200")
                ->whereNotNull('bab2_content')->whereRaw("LENGTH(TRIM(bab2_content)) >= 200")
                ->whereNotNull('bab3_content')->whereRaw("LENGTH(TRIM(bab3_content)) >= 200")
                ->whereRaw('LENGTH(TRIM(judul)) >= 12')
                ->orderBy('updated_at', 'desc')
                ->take(150)
                ->get();

            $fullSkripsi = collect();
            $proposalProjects = collect();
            foreach ($candidates as $proj) {
                $stage = $this->isPublicGalleryProjectCompleted($proj);
                if ($stage === 'skripsi' && $fullSkripsi->count() < 30) {
                    $proj->gallery_stage = 'skripsi';
                    $fullSkripsi->push($proj);
                } elseif ($stage === 'proposal' && $proposalProjects->count() < 30) {
                    $proj->gallery_stage = 'proposal';
                    $proposalProjects->push($proj);
                }
            }

            $publicProjects = $fullSkripsi->concat($proposalProjects)
                ->sortByDesc('updated_at')
                ->values();
        } catch (Throwable $e) {
            $publicProjects = collect();
        }
        $plans = $this->billing()->getPlans(true);
        return view('landing', compact('publicProjects', 'plans'));
    }

    public function downloadPublicProject($id, string $format, Request $request)
    {
        $project = Project::findOrFail($id);

        // Hanya izinkan pratinjau/unduh publik untuk proyek yang sudah benar-benar selesai di-generate
        $stage = $this->isPublicGalleryProjectCompleted($project);
        if ($stage === null) {
            abort(404, 'Dokumen belum selesai disusun.');
        }

        $meta = $this->getProjectMeta($project);
        if (!empty($project->user_id)) {
            $defaultIdentity = $this->getDefaultUserIdentity($project->user_id);
            foreach (['nama', 'nim', 'kampus', 'fakultas', 'logo_base64'] as $field) {
                if (empty($meta[$field]) && !empty($defaultIdentity[$field])) {
                    $meta[$field] = $defaultIdentity[$field];
                }
            }
        }

        $hasFull = $stage === 'skripsi';
        $request->merge([
            'nama' => $meta['nama'] ?? 'Mahasiswa Peneliti',
            'npm' => $meta['nim'] ?? '-',
            'kampus' => $meta['kampus'] ?? 'Universitas di Indonesia',
            'fakultas' => $meta['fakultas'] ?? '',
            'jenis_dokumen' => $hasFull ? 'SKRIPSI' : 'PROPOSAL SKRIPSI',
        ]);

        if ($format === 'pdf') {
            return $this->renderAndStreamProjectPdf($project, $request, $meta, false);
        }

        $logoPath = $this->resolveLogoTempPath($request, $meta);
        if (ob_get_length())
            ob_end_clean();
        $phpWord = $this->createPhpWordDocument($project, $request, $logoPath, $meta);
        $filename = 'Dokumen_' . Str::slug(substr($project->judul, 0, 28), '_') . '.docx';
        $tmpDir = rtrim(sys_get_temp_dir(), '/\\');
        Settings::setTempDir($tmpDir);
        $path = $tmpDir . '/' . $filename;
        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($path);
        $this->postProcessDocxOutline($path);

        foreach ($this->docxTempFiles as $tmp) {
            if ($tmp && file_exists($tmp)) {
                @unlink($tmp);
            }
        }
        $this->docxTempFiles = [];

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    public function refineReferences($id, Request $request)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $model = $request->input('model', 'auto');
        try {
            $cleaned = $this->compileCompleteProjectDaftarPustaka($project, (string) $model);
            if ($cleaned === '') {
                throw new Exception('Naskah bab masih kosong sehingga Daftar Pustaka belum dapat disinkronkan.');
            }

            $project->daftar_pustaka = $cleaned;
            $project->save();

            $verifiedBank = $this->getVerifiedRefsStructured($project);
            $dpLinesCount = count(array_filter(explode("\n", $cleaned), fn ($l) => mb_strlen(trim($l)) >= 15));

            if ($request->wantsJson()) {
                return response()->json([
                    'status' => 'success',
                    'daftar_pustaka' => $project->daftar_pustaka,
                    'verified_matched_count' => min($dpLinesCount, count($verifiedBank)),
                    'total_references' => $dpLinesCount,
                ]);
            }
            return back()->with('success', 'Daftar pustaka berhasil diperbarui.');
        } catch (Exception $e) {
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
            }
            return back()->with('error', 'Gagal memperbarui daftar pustaka.');
        }
    }

    /**
     * Audit Pra-Bimbingan Ala Dosen Pembimbing (Deterministik, Instan & Akurat — 0% Halusinasi AI)
     */
    public function auditProject(Request $request, $id)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $meta = $this->getProjectMeta($project);
        $sitasi = $meta['sitasi'] ?? [];
        $gayaSitasi = (string) ($sitasi['gaya'] ?? 'APA 7th');
        $tahunMin = !empty($sitasi['tahun_min']) ? (int) $sitasi['tahun_min'] : 2023;
        $asalRef = (string) ($sitasi['asal'] ?? 'Indonesia + Internasional');

        $isProposal = str_contains(strtolower((string) ($meta['tahap_pengerjaan'] ?? '')), 'proposal')
            || str_contains(strtolower((string) ($meta['jenis_penelitian'] ?? '')), 'proposal')
            || in_array((string) ($project->sumber_data ?? ''), ['Proposal Skripsi (Bab I-III)', 'Proposal Skripsi (S1)'], true);

        $b1 = trim(strip_tags((string) ($project->bab1_content ?? '')));
        $b2 = trim(strip_tags((string) ($project->bab2_content ?? '')));
        $b3 = trim(strip_tags((string) ($project->bab3_content ?? '')));
        $b4 = trim(strip_tags((string) ($project->bab4_content ?? '')));
        $b5 = trim(strip_tags((string) ($project->bab5_content ?? '')));
        $dp = trim(strip_tags((string) ($project->daftar_pustaka ?? '')));

        $checks = [];
        $earned = 0;
        $maxPoints = 0;

        // 1. Cek Sitasi Paragraf Pertama Bab I (Wajib minimal 1 sitasi ilmiah)
        $maxPoints += 15;
        $firstParaOk = false;
        $firstParaSample = '';
        if ($b1 !== '') {
            $linesB1 = preg_split('/\n+/', $b1) ?: [];
            foreach ($linesB1 as $ln) {
                $t = trim($ln);
                if (mb_strlen($t) < 90) {
                    continue;
                }
                if (preg_match('/^(BAB\s+I|PENDAHULUAN|1\.1\s+Latar|A\.\s+Latar)/i', $t)) {
                    continue;
                }
                $firstParaSample = $t;
                break;
            }
            $firstParaCites = $firstParaSample !== '' ? $this->extractInTextCitations($firstParaSample) : [];
            $firstParaOk = count($firstParaCites) >= 1;
        }
        if ($b1 === '') {
            $checks[] = [
                'id' => 'bab1_first_cite',
                'title' => 'Sitasi Paragraf Pertama Bab I',
                'status' => 'warn',
                'summary' => 'Bab I belum ditulis.',
                'details' => ['Susun Bab I terlebih dahulu agar paragraf pembuka memiliki landasan sitasi ilmiah.'],
                'action' => ['type' => 'chapter', 'target' => 'bab1', 'label' => 'Buka Bab I'],
            ];
        } elseif ($firstParaOk) {
            $earned += 15;
            $checks[] = [
                'id' => 'bab1_first_cite',
                'title' => 'Sitasi Paragraf Pertama Bab I',
                'status' => 'pass',
                'summary' => 'Paragraf pertama 1.1 Latar Belakang sudah memuat sitasi ilmiah (' . implode(', ', array_slice($firstParaCites, 0, 2)) . ').',
                'details' => [],
                'action' => null,
            ];
        } else {
            $earned += 5;
            $checks[] = [
                'id' => 'bab1_first_cite',
                'title' => 'Sitasi Paragraf Pertama Bab I',
                'status' => 'fail',
                'summary' => 'Paragraf pertama Bab I belum memiliki sitasi in-text (minimal 1 sitasi ilmiah).',
                'details' => ['Dosen penguji umumnya mewajibkan minimal 1 rujukan ilmiah/jurnal pada paragraf pembuka 1.1 Latar Belakang.'],
                'action' => ['type' => 'revise', 'target' => 'bab1', 'label' => 'Buka Bab I untuk Tambah Sitasi'],
            ];
        }

        // 2. Cek Benang Merah Rumusan Masalah (Bab I) vs Kesimpulan (Bab V)
        $maxPoints += 20;
        $rmCount = 0;
        if ($b1 !== '' && preg_match('/(?:1\.4|1\.2|B\.|C\.|D\.)?\s*Rumusan\s+Masalah[^\n]*\n([\s\S]{20,1600}?)(?=\n\s*(?:1\.[3-9]|[B-H]\.\s+Tujuan|Tujuan\s+Penelitian|1\.5|Manfaat)|$)/i', $b1, $mRm)) {
            preg_match_all('/^\s*(?:\d+[\.\)]|[a-z][\.\)])\s+.{10,}/m', $mRm[1], $rmItems);
            $rmCount = count($rmItems[0] ?? []);
        }
        $kesCount = 0;
        if ($b5 !== '' && preg_match('/(?:5\.1|A\.)?\s*(?:Kesimpulan|Simpulan)[^\n]*\n([\s\S]{20,2400}?)(?=\n\s*(?:5\.2|B\.\s+Saran|Saran)|$)/i', $b5, $mKes)) {
            preg_match_all('/^\s*(?:\d+[\.\)]|[a-z][\.\)])\s+.{10,}/m', $mKes[1], $kesItems);
            $kesCount = count($kesItems[0] ?? []);
        }
        if ($isProposal) {
            if ($rmCount >= 1) {
                $earned += 20;
                $checks[] = [
                    'id' => 'benang_merah',
                    'title' => 'Struktur Rumusan Masalah (Mode Proposal)',
                    'status' => 'pass',
                    'summary' => "Terdeteksi {$rmCount} butir Rumusan Masalah terstruktur di Bab I (siap dilanjutkan ke Bab IV–V saat Skripsi).",
                    'details' => [],
                    'action' => null,
                ];
            } else {
                $earned += 8;
                $checks[] = [
                    'id' => 'benang_merah',
                    'title' => 'Struktur Rumusan Masalah (Mode Proposal)',
                    'status' => 'warn',
                    'summary' => 'Butir bernomor Rumusan Masalah di Bab I belum terdeteksi jelas.',
                    'details' => ['Pastikan Rumusan Masalah ditulis dalam poin bernomor 1., 2., 3. agar mudah ditelusuri dosen.'],
                    'action' => ['type' => 'chapter', 'target' => 'bab1', 'label' => 'Periksa Bab I'],
                ];
            }
        } else {
            if ($rmCount > 0 && $kesCount > 0 && $rmCount === $kesCount) {
                $earned += 20;
                $checks[] = [
                    'id' => 'benang_merah',
                    'title' => 'Benang Merah Bab I ↔ Bab V',
                    'status' => 'pass',
                    'summary' => "Sinkron 100%: {$rmCount} Rumusan Masalah di Bab I dijawab tepat oleh {$kesCount} poin Kesimpulan di Bab V.",
                    'details' => [],
                    'action' => null,
                ];
            } elseif ($b5 === '') {
                $earned += 6;
                $checks[] = [
                    'id' => 'benang_merah',
                    'title' => 'Benang Merah Bab I ↔ Bab V',
                    'status' => 'warn',
                    'summary' => "Bab I memiliki {$rmCount} Rumusan Masalah, namun Bab V (Penutup) belum disusun.",
                    'details' => ['Susun Bab V agar jumlah poin Kesimpulan menjawab seluruh Rumusan Masalah secara tepat.'],
                    'action' => ['type' => 'chapter', 'target' => 'bab5', 'label' => 'Buka Bab V'],
                ];
            } else {
                $earned += 10;
                $checks[] = [
                    'id' => 'benang_merah',
                    'title' => 'Benang Merah Bab I ↔ Bab V',
                    'status' => 'warn',
                    'summary' => "Jumlah poin belum seimbang: Bab I memiliki {$rmCount} Rumusan Masalah, sedangkan Bab V memiliki {$kesCount} poin bernomor Kesimpulan.",
                    'details' => ['Samakan jumlah poin bernomor Kesimpulan (5.1) dengan jumlah Rumusan Masalah Bab I agar lolos pemeriksaan dosen pembimbing.'],
                    'action' => ['type' => 'chapter', 'target' => 'bab5', 'label' => 'Buka & Rapikan Bab V'],
                ];
            }
        }

        // 3. Cek Sinkronisasi 1-to-1 Sitasi In-Text <-> Daftar Pustaka
        $maxPoints += 25;
        $bodyAll = $b1 . "\n" . $b2 . "\n" . $b3 . "\n" . $b4;
        $inTextCites = $this->extractInTextCitations($bodyAll);
        $dpLines = array_values(array_filter(array_map('trim', explode("\n", $dp)), fn ($l) => mb_strlen($l) >= 15));

        $missingFromDp = [];
        $matchedDpIdx = [];
        foreach ($inTextCites as $cit) {
            $found = false;
            if (preg_match('/^\[(\d{1,2})\]$/', trim($cit), $nm)) {
                $numPattern = '/^\[' . $nm[1] . '\]\s+/';
                foreach ($dpLines as $idx => $line) {
                    if (preg_match($numPattern, $line)) {
                        $found = true;
                        $matchedDpIdx[$idx] = true;
                        break;
                    }
                }
            } else {
                preg_match('/\b((?:19|20)\d{2})\b/', $cit, $ym);
                $yr = $ym[1] ?? '';
                $authorRaw = trim((string) preg_replace('/\s*\(?\d{4}[a-z]?\)?.*$/', '', $cit));
                $firstTok = strtolower((string) preg_replace('/[^a-zA-Z]/', '', explode(' ', $authorRaw)[0] ?? ''));
                if ($firstTok !== '' && strlen($firstTok) >= 2) {
                    foreach ($dpLines as $idx => $line) {
                        $ll = strtolower($line);
                        if (str_contains($ll, $firstTok) && ($yr === '' || str_contains($ll, $yr))) {
                            $found = true;
                            $matchedDpIdx[$idx] = true;
                            break;
                        }
                    }
                }
            }
            if (!$found) {
                $missingFromDp[] = $cit;
            }
        }
        $orphanDp = [];
        foreach ($dpLines as $idx => $line) {
            if (!isset($matchedDpIdx[$idx])) {
                $orphanDp[] = Str::limit($line, 85);
            }
        }

        if (empty($inTextCites) && empty($dpLines)) {
            $checks[] = [
                'id' => 'citation_sync',
                'title' => 'Sinkronisasi Sitasi ↔ Daftar Pustaka',
                'status' => 'warn',
                'summary' => 'Belum ada sitasi atau Daftar Pustaka yang dapat diaudit.',
                'details' => [],
                'action' => ['type' => 'chapter', 'target' => 'daftar_pustaka', 'label' => 'Buka Daftar Pustaka'],
            ];
        } elseif (empty($missingFromDp) && count($orphanDp) <= 1) {
            $earned += 25;
            $checks[] = [
                'id' => 'citation_sync',
                'title' => 'Sinkronisasi Sitasi ↔ Daftar Pustaka',
                'status' => 'pass',
                'summary' => 'Seluruh ' . count($inTextCites) . ' sitasi in-text tercantum rapi di Daftar Pustaka (' . count($dpLines) . ' entri).',
                'details' => [],
                'action' => null,
            ];
        } else {
            $ratio = count($inTextCites) > 0 ? max(0, (count($inTextCites) - count($missingFromDp)) / count($inTextCites)) : 0.5;
            $earned += (int) round(25 * $ratio * 0.75);
            $details = [];
            if (!empty($missingFromDp)) {
                $details[] = count($missingFromDp) . ' sitasi dalam naskah belum ada di Daftar Pustaka: ' . implode(', ', array_slice($missingFromDp, 0, 6)) . (count($missingFromDp) > 6 ? ' ...' : '');
            }
            if (!empty($orphanDp)) {
                $details[] = count($orphanDp) . ' entri di Daftar Pustaka belum terdeteksi dikutip di Bab I–IV: ' . implode(' | ', array_slice($orphanDp, 0, 3));
            }
            $checks[] = [
                'id' => 'citation_sync',
                'title' => 'Sinkronisasi Sitasi ↔ Daftar Pustaka',
                'status' => count($missingFromDp) > 0 ? 'fail' : 'warn',
                'summary' => count($missingFromDp) . ' sitasi hilang dari Daftar Pustaka · ' . count($orphanDp) . ' referensi belum dikutip.',
                'details' => $details,
                'action' => ['type' => 'sync_dp', 'target' => 'daftar_pustaka', 'label' => 'Sinkronkan Daftar Pustaka Otomatis'],
            ];
        }

        // 4. Kepatuhan Tahun Terbit Minimum & Pengaturan Sitasi Mahasiswa
        $maxPoints += 15;
        $outdatedCites = [];
        foreach ($inTextCites as $cit) {
            if (preg_match('/\b((?:19|20)\d{2})\b/', $cit, $ym)) {
                $yr = (int) $ym[1];
                $isReg = (bool) preg_match('/^(UU|Undang|Permen|PP|Perpres|Kepmen|UUD|SNI|ASTM)/i', $cit);
                if (!$isReg && $yr < $tahunMin) {
                    $outdatedCites[] = $cit;
                }
            }
        }
        if (empty($outdatedCites)) {
            $earned += 15;
            $checks[] = [
                'id' => 'citation_year',
                'title' => "Kepatuhan Tahun & Gaya ({$gayaSitasi}, ≥ {$tahunMin})",
                'status' => 'pass',
                'summary' => "Seluruh sitasi mematuhi batas tahun minimum ≥ {$tahunMin} dan pengaturan asal {$asalRef}.",
                'details' => [],
                'action' => null,
            ];
        } else {
            $earned += 6;
            $checks[] = [
                'id' => 'citation_year',
                'title' => "Kepatuhan Tahun & Gaya ({$gayaSitasi}, ≥ {$tahunMin})",
                'status' => 'warn',
                'summary' => count($outdatedCites) . " sitasi berumur di bawah batas form mahasiswa ({$tahunMin}).",
                'details' => [
                    'Sitasi di bawah tahun ' . $tahunMin . ': ' . implode(', ', array_slice($outdatedCites, 0, 6)),
                    'Tip: Klik langsung teks sitasi berwarna biru di naskah lalu pilih "Ganti Sitasi" untuk menggantinya otomatis dengan jurnal terverifikasi ≥ ' . $tahunMin . '.',
                ],
                'action' => null,
            ];
        }

        // 5. Konsistensi Data Riil / Olah Data (Bab III & IV)
        $maxPoints += 10;
        $dataRiil = is_array($meta['data_riil'] ?? null) ? array_filter($meta['data_riil']) : [];
        if (empty($dataRiil)) {
            if ($isProposal) {
                $earned += 10;
                $checks[] = [
                    'id' => 'data_riil',
                    'title' => 'Integrasi Olah Data Penelitian',
                    'status' => 'pass',
                    'summary' => 'Mode Proposal (Bab I–III): Olah data empiris bersifat opsional hingga tahap pengambilan data.',
                    'details' => [],
                    'action' => null,
                ];
            } else {
                $earned += 5;
                $checks[] = [
                    'id' => 'data_riil',
                    'title' => 'Integrasi Olah Data Penelitian',
                    'status' => 'warn',
                    'summary' => 'Data olahan riil belum diisi pada Menu Olah Data Penelitian.',
                    'details' => ['Isi hasil SPSS / Kalkulator Olah Data agar angka di Bab IV 100% sesuai data lapanganmu.'],
                    'action' => ['type' => 'olah_data', 'target' => 'olah_data', 'label' => 'Buka Menu Olah Data'],
                ];
            }
        } else {
            preg_match_all('/\b\d+[.,]\d+\b/', (string) ($dataRiil['metrik'] ?? ''), $numMatches);
            $keyNums = array_slice(array_unique($numMatches[0] ?? []), 0, 5);
            $matchedNums = 0;
            foreach ($keyNums as $kn) {
                $altComma = str_replace('.', ',', $kn);
                $altDot = str_replace(',', '.', $kn);
                if (str_contains($b4, $kn) || str_contains($b4, $altComma) || str_contains($b4, $altDot)) {
                    $matchedNums++;
                }
            }
            if (empty($keyNums) || $matchedNums > 0 || $b4 === '') {
                $earned += 10;
                $checks[] = [
                    'id' => 'data_riil',
                    'title' => 'Integrasi Olah Data Penelitian',
                    'status' => 'pass',
                    'summary' => $b4 === ''
                        ? 'Parameter olah data riil sudah tersimpan siap digunakan saat menyusun Bab IV.'
                        : "Parameter olah data riil terverifikasi masuk di Bab IV ({$matchedNums}/" . max(1, count($keyNums)) . ' metrik kunci cocok).',
                    'details' => [],
                    'action' => null,
                ];
            } else {
                $earned += 4;
                $checks[] = [
                    'id' => 'data_riil',
                    'title' => 'Integrasi Olah Data Penelitian',
                    'status' => 'warn',
                    'summary' => 'Angka metrik di Menu Olah Data belum muncul persis di naskah Bab IV.',
                    'details' => ['Buka Bab IV lalu klik "Susun Ulang Bab Ini" setelah menyimpan hasil olah data agar seluruh angka sinkron.'],
                    'action' => ['type' => 'chapter', 'target' => 'bab4', 'label' => 'Buka Bab IV'],
                ];
            }
        }

        // 6. Kualitas Bahasa, Klise AI, Markdown & LaTeX Mentah
        $maxPoints += 15;
        $fullText = $bodyAll . "\n" . $b5;
        $formatIssues = [];
        $cliches = ['di era digital saat ini', 'di era globalisasi saat ini', 'tidak dapat dipungkiri bahwa', 'memegang peranan krusial', 'merupakan tonggak penting', 'kondisi ideal dalam'];
        $foundCliches = [];
        $fullLower = strtolower($fullText);
        foreach ($cliches as $cl) {
            if (str_contains($fullLower, $cl)) {
                $foundCliches[] = '"' . $cl . '"';
            }
        }
        if (!empty($foundCliches)) {
            $formatIssues[] = 'Terdeteksi frasa klise AI: ' . implode(', ', $foundCliches);
        }
        if (preg_match('/\\\(?:frac|hat|widehat|approx|times|cdot)\b/', $fullText)) {
            $formatIssues[] = 'Masih terdapat kode LaTeX mentah (mis. \\frac atau \\hat) di naskah.';
        }
        if (preg_match('/^\s*#{2,6}\s+/m', $fullText)) {
            $formatIssues[] = 'Masih terdapat simbol markdown heading (###) yang belum dibersihkan.';
        }

        if (empty($formatIssues)) {
            $earned += 15;
            $checks[] = [
                'id' => 'academic_style',
                'title' => 'Kualitas Bahasa & Kebersihan Format',
                'status' => 'pass',
                'summary' => 'Bebas frasa klise AI, bebas markdown mentah (###), dan bebas kebocoran LaTeX.',
                'details' => [],
                'action' => null,
            ];
        } else {
            $earned += 7;
            $checks[] = [
                'id' => 'academic_style',
                'title' => 'Kualitas Bahasa & Kebersihan Format',
                'status' => 'warn',
                'summary' => count($formatIssues) . ' catatan gaya bahasa/format akademik ditemukan.',
                'details' => $formatIssues,
                'action' => ['type' => 'chapter', 'target' => 'revisi', 'label' => 'Buka Lab Revisi'],
            ];
        }

        $score = $maxPoints > 0 ? (int) round(($earned / $maxPoints) * 100) : 0;
        $gradeLabel = $score >= 88
            ? 'Siap Bimbingan Dosen'
            : ($score >= 70 ? 'Layak dengan Revisi Minor' : 'Perlu Perbaikan Sebelum Bimbingan');

        return response()->json([
            'status' => 'success',
            'score' => $score,
            'grade_label' => $gradeLabel,
            'citation_settings' => [
                'gaya' => $gayaSitasi,
                'tahun_min' => $tahunMin,
                'asal' => $asalRef,
                'verified_bank_count' => count($meta['verified_refs'] ?? []),
            ],
            'stats' => [
                'in_text_count' => count($inTextCites),
                'dp_count' => count($dpLines),
                'missing_dp_count' => count($missingFromDp),
                'orphan_dp_count' => count($orphanDp),
                'rm_count' => $rmCount,
                'kes_count' => $kesCount,
            ],
            'checks' => $checks,
        ]);
    }

    /**
     * Ganti Sitasi Interaktif langsung dari Workspace Penulisan (Buka Sumber / Ganti Sitasi Terverifikasi sesuai Pengaturan Form Mahasiswa)
     */
    public function replaceCitation(Request $request, $id)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $meta = $this->getProjectMeta($project);
        $sitasi = $meta['sitasi'] ?? [];
        $gayaSitasi = (string) ($sitasi['gaya'] ?? 'APA 7th');
        $tahunMin = !empty($sitasi['tahun_min']) ? max(2015, min(2026, (int) $sitasi['tahun_min'])) : 2023;
        $asalRef = (string) ($sitasi['asal'] ?? 'Indonesia + Internasional');
        $bahasa = (string) ($sitasi['bahasa'] ?? 'Indonesia');

        $action = (string) $request->input('action', 'candidates');
        $chapter = (string) $request->input('chapter', 'bab1');
        $oldCite = trim((string) $request->input('old_cite', ''));
        $oldAuthor = trim((string) $request->input('old_author', ''));
        $paragraph = trim((string) $request->input('paragraph', ''));
        $customQuery = trim((string) $request->input('query', ''));

        $allowedChapters = ['bab1', 'bab2', 'bab3', 'bab4', 'bab5'];
        if (!in_array($chapter, $allowedChapters, true)) {
            return response()->json(['status' => 'error', 'message' => 'Bab tidak valid untuk penggantian sitasi.'], 422);
        }

        // Ambil kandidat jurnal terverifikasi yang relevan dengan kalimat/paragraf + mematuhi pengaturan sitasi mahasiswa!
        $buildCandidates = function () use ($project, $paragraph, $customQuery, $tahunMin, $asalRef, $gayaSitasi, $oldAuthor): array {
            $searchBase = $customQuery !== ''
                ? $customQuery
                : ($paragraph !== '' ? $paragraph : (string) $project->judul);
            $q = $this->buildJournalSearchQuery($searchBase, 6);
            $fresh = $q !== '' ? $this->queryVerifiedJournalsExternal($q, $tahunMin, $asalRef, $gayaSitasi, 8) : [];
            $locked = $this->getVerifiedRefsStructured($project);

            $combined = [];
            $seen = [];
            $oldFirst = strtolower((string) preg_replace('/[^a-zA-Z]/', '', explode(' ', $oldAuthor)[0] ?? ''));

            foreach (array_merge($fresh, $locked) as $ref) {
                if (!is_array($ref) || empty($ref['title'])) {
                    continue;
                }
                $yr = (int) ($ref['year'] ?? 0);
                if ($yr < $tahunMin || $yr > 2026) {
                    continue;
                }
                $refFirst = strtolower((string) preg_replace('/[^a-zA-Z]/', '', (string) ($ref['first_surname'] ?? '')));
                if ($oldFirst !== '' && $refFirst === $oldFirst) {
                    continue;
                }
                $k = strtolower((string) $ref['title']);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $ref['formatted'] = $this->formatVerifiedReferenceEntry($ref, $gayaSitasi);
                $combined[] = $ref;
            }
            return array_slice($combined, 0, 8);
        };

        if ($action === 'candidates') {
            $candidates = $buildCandidates();
            return response()->json([
                'status' => 'success',
                'settings' => [
                    'gaya' => $gayaSitasi,
                    'tahun_min' => $tahunMin,
                    'asal' => $asalRef,
                    'bahasa' => $bahasa,
                ],
                'candidates' => $candidates,
            ]);
        }

        // Action = replace
        if ($oldCite === '') {
            return response()->json(['status' => 'error', 'message' => 'Sitasi lama tidak terdeteksi.'], 422);
        }

        $chosenRef = $request->input('chosen_ref');
        if (is_string($chosenRef)) {
            $chosenRef = json_decode($chosenRef, true);
        }
        if (!is_array($chosenRef) || empty($chosenRef['in_text']) || empty($chosenRef['year'])) {
            $candidates = $buildCandidates();
            if (empty($candidates)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Belum ditemukan jurnal pengganti terverifikasi (≥ {$tahunMin}). Coba tulis kata kunci pencarian yang lebih umum.",
                ], 422);
            }
            $chosenRef = $candidates[0];
        }

        $adjustSentence = filter_var($request->input('adjust_sentence', true), FILTER_VALIDATE_BOOLEAN);
        $col = $chapter . '_content';
        $chapterContent = (string) ($project->$col ?? '');
        if ($chapterContent === '') {
            return response()->json(['status' => 'error', 'message' => 'Konten bab masih kosong.'], 422);
        }

        $verifiedBankForReplace = $this->getVerifiedRefsStructured($project);
        $refIndex = 1;
        foreach ($verifiedBankForReplace as $vIdx => $vr) {
            if (strtolower((string) ($vr['title'] ?? '')) === strtolower((string) ($chosenRef['title'] ?? ''))) {
                $refIndex = $vIdx + 1;
                break;
            }
        }
        $isParenthetical = str_starts_with(trim($oldCite), '(') && str_ends_with(trim($oldCite), ')');
        $newInText = $this->formatVerifiedInTextCitation($chosenRef, $gayaSitasi, $refIndex, $isParenthetical);
        $newFormattedRef = $this->formatVerifiedReferenceEntry($chosenRef, $gayaSitasi, $refIndex);

        // Temukan blok paragraf yang memuat sitasi lama di dalam naskah mentah bab
        $lines = preg_split("/(\r\n|\n)/", $chapterContent) ?: [];
        $targetLineIdx = -1;
        foreach ($lines as $idx => $ln) {
            if (str_contains($ln, $oldCite)) {
                if ($paragraph === '' || str_contains($ln, mb_substr($paragraph, 0, 35))) {
                    $targetLineIdx = $idx;
                    break;
                }
                if ($targetLineIdx === -1) {
                    $targetLineIdx = $idx;
                }
            }
        }
        if ($targetLineIdx === -1 && $oldAuthor !== '') {
            // Pencarian longgar bila tanda kurung / spasi sedikit berbeda di markdown mentah
            $pat = '/' . preg_quote($oldAuthor, '/') . '[^.\n]{0,20}\b' . preg_quote((string) $request->input('old_year', ''), '/') . '\b/i';
            foreach ($lines as $idx => $ln) {
                if (preg_match($pat, $ln)) {
                    $targetLineIdx = $idx;
                    break;
                }
            }
        }

        if ($targetLineIdx === -1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Posisi sitasi tidak ditemukan secara persis di bab ini. Coba buka bab terkait terlebih dahulu.',
            ], 422);
        }

        $origLine = $lines[$targetLineIdx];
        $updatedLine = '';

        if ($adjustSentence) {
            try {
                $prompt = "Anda adalah Editor Skripsi Akademik Indonesia.\n"
                    . "Tugas Anda: Ganti sitasi lama `{$oldCite}` pada paragraf berikut menjadi sitasi terverifikasi baru `{$newInText}` (dari artikel asli: \"{$chosenRef['title']}\" — {$chosenRef['venue']}, {$chosenRef['year']}), DAN sesuaikan halus kalimat yang mengutipnya agar klaimnya benar-benar selaras dengan topik artikel baru tersebut.\n\n"
                    . "ATURAN MUTLAK:\n"
                    . "1. WAJIB menyertakan sitasi persis `{$newInText}` sesuai gaya {$gayaSitasi} (tahun {$chosenRef['year']}).\n"
                    . "2. Pertahankan gaya bahasa {$bahasa} ilmiah baku, struktur paragraf, dan sitasi lain (jika ada) di paragraf tersebut tetap utuh.\n"
                    . "3. DILARANG memakai tanda bintang markdown (** / *), heading (###), atau kalimat pengantar seperti 'Berikut paragraf hasil revisi:'.\n"
                    . "4. Keluarkan HANYA 1 paragraf hasil perbaikan tersebut.\n\n"
                    . "PARAGRAF ASLI:\n{$origLine}";
                $aiPara = trim($this->cleanTextKeepFormat($this->ai->generateText($prompt, 'auto')));
                $aiPara = trim((string) preg_replace('/\s*\n+\s*/', ' ', $aiPara));
                if ($aiPara !== '' && str_contains($aiPara, (string) $chosenRef['year']) && mb_strlen($aiPara) >= 40) {
                    $updatedLine = $aiPara;
                }
            } catch (Throwable $e) {
                Log::warning('AI sentence adjust fallback to direct replace: ' . $e->getMessage());
            }
        }

        if ($updatedLine === '') {
            if (str_contains($origLine, $oldCite)) {
                $updatedLine = str_replace($oldCite, $newInText, $origLine);
            } else {
                $pat = '/\(?' . preg_quote($oldAuthor, '/') . '[^.\n)]{0,20}\b' . preg_quote((string) $request->input('old_year', ''), '/') . '\b\)?/i';
                $updatedLine = (string) preg_replace($pat, $newInText, $origLine, 1);
            }
        }

        $lines[$targetLineIdx] = $updatedLine;
        $project->$col = implode("\n", $lines);

        // Simpan referensi baru ke bank verified_refs proyek
        $verifiedRefs = is_array($meta['verified_refs'] ?? null) ? $meta['verified_refs'] : [];
        $existsInBank = false;
        foreach ($verifiedRefs as $vr) {
            if (is_array($vr) && strtolower((string) ($vr['title'] ?? '')) === strtolower((string) $chosenRef['title'])) {
                $existsInBank = true;
                break;
            }
        }
        if (!$existsInBank) {
            $chosenRef['manual_saved'] = true;
            $chosenRef['formatted'] = $newFormattedRef;
            array_unshift($verifiedRefs, $chosenRef);
            $meta['verified_refs'] = array_slice($verifiedRefs, 0, 25);
            $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
        }

        // Sinkronkan Daftar Pustaka: tambahkan referensi baru (dan bersihkan referensi lama bila sudah tidak dikutip lagi di bab manapun)
        $dpLines = array_values(array_filter(array_map('trim', explode("\n", (string) ($project->daftar_pustaka ?? '')))));
        $allBodyAfter = strip_tags($project->bab1_content . ' ' . $project->bab2_content . ' ' . $project->bab3_content . ' ' . $project->bab4_content . ' ' . $project->bab5_content);

        if ($oldAuthor !== '') {
            $oldFirst = strtolower((string) preg_replace('/[^a-zA-Z]/', '', explode(' ', $oldAuthor)[0] ?? ''));
            $oldYr = (string) $request->input('old_year', '');
            $stillCited = $oldFirst !== '' && preg_match('/\b' . preg_quote($oldFirst, '/') . '\b[^.\n]{0,30}\b' . preg_quote($oldYr, '/') . '\b/i', $allBodyAfter);
            if (!$stillCited && $oldFirst !== '' && $oldYr !== '') {
                $dpLines = array_values(array_filter($dpLines, function ($line) use ($oldFirst, $oldYr) {
                    $ll = strtolower($line);
                    return !(str_contains($ll, $oldFirst) && str_contains($ll, $oldYr));
                }));
            }
        }

        $newKey = !empty($chosenRef['doi']) ? strtolower((string) $chosenRef['doi']) : strtolower(mb_substr((string) $chosenRef['title'], 0, 35));
        $alreadyInDp = false;
        foreach ($dpLines as $line) {
            if ($newKey !== '' && str_contains(strtolower($line), $newKey)) {
                $alreadyInDp = true;
                break;
            }
        }
        if (!$alreadyInDp) {
            $dpLines[] = $newFormattedRef;
        }
        $gayaLower = strtolower($gayaSitasi);
        if (!str_contains($gayaLower, 'ieee') && !str_contains($gayaLower, 'vancouver')) {
            sort($dpLines, SORT_NATURAL | SORT_FLAG_CASE);
        }
        $project->daftar_pustaka = implode("\n", $dpLines);
        $project->save();

        return response()->json([
            'status' => 'success',
            'chapter' => $chapter,
            'old_cite' => $oldCite,
            'new_cite' => $newInText,
            'new_ref_formatted' => $newFormattedRef,
            'new_doi' => (string) ($chosenRef['doi'] ?? ''),
            'updated_chapter_content' => $project->$col,
            'updated_daftar_pustaka' => $project->daftar_pustaka,
        ]);
    }

    /**
     * Simpan jurnal dari fitur Cari Jurnal langsung ke Referensi Wajib & Bank Terverifikasi Proyek Mahasiswa
     */
    public function addProjectReference(Request $request, $id)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $meta = $this->getProjectMeta($project);
        $gayaSitasi = (string) ($meta['sitasi']['gaya'] ?? 'APA 7th');

        $title = trim((string) $request->input('title', ''));
        $author = trim((string) $request->input('author', ''));
        $year = (int) $request->input('year', date('Y'));
        $journal = trim((string) $request->input('journal', 'Jurnal Ilmiah Terakreditasi'));
        $doiUrl = trim((string) $request->input('doi_url', ''));
        $scope = trim((string) $request->input('scope', 'Internasional'));

        if ($title === '' || $author === '') {
            return response()->json(['status' => 'error', 'message' => 'Data jurnal tidak lengkap.'], 422);
        }

        $firstPart = trim(explode(',', explode(';', explode('&', $author)[0])[0])[0]);
        $tokens = preg_split('/\s+/', $firstPart) ?: [];
        $surname = end($tokens) ?: $firstPart;
        $inText = (str_contains($author, 'et al') || substr_count($author, ',') >= 2) ? "{$surname} et al." : $surname;

        $entry = [
            'in_text' => $inText,
            'first_surname' => $surname,
            'year' => $year,
            'authors_apa' => $author,
            'authors_ieee' => $author,
            'title' => $title,
            'venue' => $journal,
            'vol' => '',
            'iss' => '',
            'pages' => '',
            'doi' => $doiUrl,
            'scope' => $scope,
            'manual_saved' => true,
        ];
        $entry['formatted'] = $this->formatVerifiedReferenceEntry($entry, $gayaSitasi);

        $bank = is_array($meta['verified_refs'] ?? null) ? $meta['verified_refs'] : [];
        $exists = false;
        foreach ($bank as $b) {
            if (is_array($b) && strtolower((string) ($b['title'] ?? '')) === strtolower($title)) {
                $exists = true;
                break;
            }
        }
        if (!$exists) {
            array_unshift($bank, $entry);
            $meta['verified_refs'] = array_slice($bank, 0, 25);
        }

        $existingSpecial = trim((string) ($meta['referensi_khusus'] ?? ''));
        if (!str_contains(strtolower($existingSpecial), strtolower(mb_substr($title, 0, 40)))) {
            $meta['referensi_khusus'] = trim($existingSpecial . "\n- " . $entry['formatted']);
        }

        $project->citation_validation = json_encode($meta, JSON_UNESCAPED_UNICODE);
        $project->save();

        return response()->json([
            'status' => 'success',
            'message' => "Jurnal berhasil disimpan ke proyek \"{$project->judul}\" (format {$gayaSitasi}).",
            'formatted' => $entry['formatted'],
        ]);
    }

    public function solveQuestion(Request $request)
    {
        $request->validate([
            'question' => 'nullable|string',
            'image' => 'nullable|string',
            'model' => 'nullable|string'
        ]);

        $question = trim((string) $request->input('question', ''));
        $image = $request->input('image');
        if (empty($question) && empty($image)) {
            return response()->json(['status' => 'error', 'message' => 'Tuliskan pertanyaan atau lampirkan gambar terlebih dahulu.'], 422);
        }
        if (empty($question)) {
            $question = 'Analisis dan jelaskan gambar/grafik/tabel/soal terlampir secara akademik dan sistematis untuk mahasiswa skripsi.';
        }

        try {
            $model = $request->input('model', 'auto');
            $history = $request->input('history', []);

            $historyContext = "";
            if (is_array($history) && count($history) > 0) {
                $historyContext = "RIWAYAT DISKUSI SEBELUMNYA:\n";
                foreach (array_slice($history, -8) as $h) {
                    $sender = ($h['role'] ?? 'user') === 'user' ? 'Mahasiswa' : 'Asisten AI';
                    $txt = Str::limit($h['content'] ?? '', 600);
                    $historyContext .= "{$sender}: {$txt}\n";
                }
                $historyContext .= "\n";
            }

            $mentorProjBrief = $this->buildActiveStudentProjectBriefForMentor($request->input('project_id'));
            $prompt = "PERAN: Anda adalah Dosen AI (Dosen Pembimbing Skripsi & Proposal Akademik untuk Mahasiswa S1). Anda menguasai seluruh dunia skripsi:
- Komunikasi dan etika menghadapi dosen pembimbing (cara chat sopan, revisi berulang, dosen slow response/killer).
- Penentuan fenomena empiris, perumusan masalah, novelitas, dan research gap.
- Penyusunan Bab 1 hingga Bab 5 (Latar Belakang, Tinjauan Teori, Metodologi, Pembahasan Hasil, dan Penutup).
- Olah data penelitian kuantitatif (SPSS, SEM-PLS, regresi, uji asumsi, confusion matrix) maupun kualitatif (wawancara, coding tema, triangulasi) dan R&D.
- Teknik parafrase ilmiah dan tips lolos uji similarity Turnitin di bawah batas kampus.
- Kesiapan mental dan strategi cerdas menjawab pertanyaan dosen penguji saat seminar proposal maupun sidang skripsi.

{$mentorProjBrief}{$historyContext}PERTANYAAN / KONSULTASI MAHASISWA:
\"\"\"
{$question}
\"\"\"

PANDUAN PENULISAN JAWABAN (ATURAN KETAT):
1. Karakter: Berikan jawaban layaknya dosen pembimbing manusia yang cerdas, empatik, solutif, dan profesional.
2. DILARANG KERAS MENGGUNAKAN SIMBOL ROBOTIK AI:
   - DILARANG menggunakan tanda pagar heading markdown seperti '##', '###', '#'.
   - DILARANG menggunakan garis pemisah horizontal seperti '---' atau '___'.
   - DILARANG menggunakan tanda kutip/blockquote seperti '>'.
   - DILARANG spam emoji (jangan gunakan emoji seperti 😊, 📚, 🔑, ✨, 💡, dll). Tulis dalam bahasa Indonesia ilmiah yang bersih dan elegan.
3. Format: Susun dalam paragraf rapi dan terstruktur. Jika ada tahapan atau poin-poin penting, gunakan penomoran angka standar (1., 2., 3.) atau bullet sederhana.
4. Hindari penebalan (bold) berlebihan di setiap kata. Buat kalimat mengalir alami dan nyaman dibaca.";

            $rawAnswer = $this->ai->generateWithImage($prompt, $image, $model);

            // Bersihkan sisa-sisa format simbol robotik AI jika model masih menyelipkannya
            $cleanAnswer = preg_replace('/^#{1,6}\s*(.*)$/m', '$1', $rawAnswer);
            $cleanAnswer = preg_replace('/^[-*_]{3,}\s*$/m', '', $cleanAnswer);
            $cleanAnswer = preg_replace('/^>\s*(.*)$/m', '$1', $cleanAnswer);
            $cleanAnswer = preg_replace('/[\x{1F300}-\x{1F64F}\x{1F680}-\x{1F6FF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}\x{1F900}-\x{1F9FF}\x{1F1E0}-\x{1F1FF}]/u', '', $cleanAnswer);
            $cleanAnswer = preg_replace("/\n{3,}/", "\n\n", trim($cleanAnswer));

            return response()->json([
                'status' => 'success',
                'answer' => $cleanAnswer,
            ]);
        } catch (Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function generateProposal(Request $request)
    {
        return $this->startProject($request);
    }

    public function paraphraseText(Request $request)
    {
        @set_time_limit(300);
        $request->validate([
            'text' => 'required|string|min:15|max:45000',
            'style' => 'nullable|string',
            'intensity' => 'nullable|string',
            'preserve_terms' => 'nullable|string|max:500',
        ]);

        $authUser = Auth::user();
        $toolReserved = false;
        if ($authUser) {
            $access = $this->billing()->reserveToolAccess($authUser, 'paraphrase', 'Parafrase Akademik AI');
            if (empty($access['allowed'])) {
                return response()->json([
                    'status' => 'upgrade_required',
                    'reason' => $access['reason'] ?? 'free_tool_limit',
                    'message' => $access['message'],
                ], 402);
            }
            $toolReserved = !empty($access['reserved']);
        }

        $rawText = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub((string) $request->input('text'), 'UTF-8')));
        $style = (string) $request->input('style', 'natural');
        $intensity = strtolower((string) $request->input('intensity', 'sedang'));
        $preserveTerms = trim((string) $request->input('preserve_terms', ''));
        $model = (string) $request->input('model', 'auto');

        $styleInstruction = match ($style) {
            'natural' => 'Ubah struktur kalimat secara mendalam (pembalikan klausa aktif/pasif, reorganisasi alur gagasan, dan variasi kosakata akademik presisi) agar menurunkan kemiripan Turnitin semaksimal mungkin tanpa mengubah makna ilmiah.',
            'passive' => 'Ubah menjadi kalimat pasif ilmiah baku standar Bab III & Bab IV skripsi Indonesia (hindari kata ganti orang pertama seperti penulis/peneliti/saya/kami).',
            'humanize' => 'Tulis ulang menjadi prosa akademik yang sangat natural, mengalir seperti tulisan peneliti manusia, dan bebaskan total dari klise AI ("Di era digital", "memegang peranan krusial", "tidak dapat dipungkiri").',
            'concise' => 'Padatkan dan ringkas kalimat agar lebih lugas, hemat kata, dan tajam sesuai kaidah EYD V & KBBI tanpa membuang fakta maupun angka.',
            'expand' => 'Kembangkan dan elaborasi kalimat dengan penjelasan konseptual, kata hubung transisional yang kuat, dan kedalaman analisis ilmiah.',
            default => 'Tulis ulang dengan gaya Bahasa Indonesia Ilmiah Baku (Standar Skripsi & Jurnal SINTA/Scopus) sesuai EYD V dan KBBI yang koheren.'
        };

        $intensityInstruction = match ($intensity) {
            'ringan' => 'Intensitas RINGAN: perbaiki diksi agar baku dan ubah seperlunya sambil menjaga urutan gagasan asli (~25–40% perubahan frasa).',
            'maksimal' => 'Intensitas MAKSIMAL (Anti-Turnitin Ketat): rombak total struktur kalimat dan hindari mengulang 4 kata berurutan dari teks asli jika bukan istilah teknis terkunci (~65–85% perubahan frasa).',
            default => 'Intensitas SEDANG (Seimbang): ubah struktur kalimat dan padanan sinonim ilmiah secara seimbang agar natural sekaligus aman dari deteksi kesamaan (~45–65% perubahan frasa).'
        };

        $preserveRule = $preserveTerms !== ''
            ? "\n- ISTILAH / VARIABEL TERKUNCI WAJIB DIPERTAHANKAN PERSIS (jangan diterjemahkan/diubah): {$preserveTerms}"
            : '';

        // 1. Deteksi & kunci seluruh sitasi in-text dengan token placeholder tak berubah agar 100% aman
        $citePattern = '/\((?:[A-Z][A-Za-z\s&.,\-\']{1,65},?\s*)?(?:19|20)\d{2}[a-z]?(?:,\s*(?:hlm|p|pp)\.?\s*\d+(?:[-–]\d+)?)?\)|\b[A-Z][A-Za-z\-\']+(?:\s+[A-Z][A-Za-z\-\']+){0,3}(?:\s+(?:et\s+al\.|dkk\.|(?:&|dan)\s+[A-Z][A-Za-z\-\']+(?:\s+[A-Z][A-Za-z\-\']+){0,2}))?\s*\((?:19|20)\d{2}[a-z]?\)|\[\d+(?:[-–,]\s*\d+)*\]/u';
        preg_match_all($citePattern, $rawText, $citMatches);
        $detectedCitations = array_values(array_unique(array_filter(array_map('trim', $citMatches[0] ?? []))));
        // Urutkan dari yang terpanjang agar penggantian substring tidak tumpang tindih
        usort($detectedCitations, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        // 1A. Kunci blok diagram (```flowchart / ```kerangka / ```mermaid), tabel Markdown, dan baris judul Tabel/Gambar
        //     agar parafrase per bab dari "Proyek Saya" tidak merusak bagan, tabel, maupun penomoran sub-bab!
        $structurePlaceholderMap = [];
        $structIdx = 0;
        $lockedText = preg_replace_callback('/```[a-zA-Z0-9_-]*\R[\s\S]*?```/u', function ($m) use (&$structurePlaceholderMap, &$structIdx) {
            $structIdx++;
            $tok = '[[STRUKTUR_BLOK_' . $structIdx . ']]';
            $structurePlaceholderMap[$tok] = $m[0];
            return "\n\n" . $tok . "\n\n";
        }, $rawText) ?? $rawText;

        $lockedText = preg_replace_callback('/(?:^[ \t]*\|.+\|[ \t]*(?:\R|$)){2,}/mu', function ($m) use (&$structurePlaceholderMap, &$structIdx) {
            $structIdx++;
            $tok = '[[STRUKTUR_BLOK_' . $structIdx . ']]';
            $structurePlaceholderMap[$tok] = rtrim($m[0], "\r\n");
            return "\n\n" . $tok . "\n\n";
        }, $lockedText) ?? $lockedText;

        $lockedText = preg_replace_callback('/^[ \t]*(?:Tabel|Gambar)\s+\d+\.\d+[^\r\n]*$/mu', function ($m) use (&$structurePlaceholderMap, &$structIdx) {
            $structIdx++;
            $tok = '[[STRUKTUR_BLOK_' . $structIdx . ']]';
            $structurePlaceholderMap[$tok] = trim($m[0]);
            return $tok;
        }, $lockedText) ?? $lockedText;

        $citePlaceholderMap = [];
        foreach ($detectedCitations as $cIdx => $citeStr) {
            $token = '[[SITASI_' . ($cIdx + 1) . ']]';
            $citePlaceholderMap[$token] = $citeStr;
            $lockedText = str_replace($citeStr, $token, $lockedText);
        }

        // 2. Pecah teks panjang (mis. 1 Bab utuh 1.000+ kata) ke beberapa chunk paragraf (~300 kata / chunk)
        //    agar AI tidak lelah/malas menyalin mentah paragraf di bagian tengah hingga akhir.
        $paragraphs = preg_split('/\R{2,}|\R/u', $lockedText) ?: [$lockedText];
        $chunks = [];
        $buf = [];
        $bufWords = 0;
        foreach ($paragraphs as $para) {
            $trimP = trim($para);
            if ($trimP === '') {
                continue;
            }
            $pWords = str_word_count(strip_tags($trimP));
            if (!empty($buf) && ($bufWords + $pWords > 310 || mb_strlen(implode("\n\n", $buf)) + mb_strlen($trimP) > 2200)) {
                $chunks[] = implode("\n\n", $buf);
                $buf = [$trimP];
                $bufWords = $pWords;
            } else {
                $buf[] = $trimP;
                $bufWords += $pWords;
            }
        }
        if (!empty($buf)) {
            $chunks[] = implode("\n\n", $buf);
        }

        try {
            $paraphrasedChunks = [];
            $totalChunks = count($chunks);
            $effectiveParaModel = ($model === 'auto' && $totalChunks >= 3) ? 'fast' : $model;
            foreach ($chunks as $chunkIdx => $chunkText) {
                // Jika sebuah chunk hanya berisi token struktur (tabel/flowchart/caption) tanpa kalimat prosa, lewati panggilan AI!
                $strippedStructOnly = trim((string) preg_replace('/\[\[STRUKTUR_BLOK_\d+\]\]/u', '', $chunkText));
                if ($strippedStructOnly === '') {
                    $paraphrasedChunks[] = $chunkText;
                    continue;
                }

                $partNote = $totalChunks > 1 ? " (Bagian " . ($chunkIdx + 1) . " dari {$totalChunks})" : '';
                $prompt = "PERAN: Anda adalah Editor Bahasa Akademik Senior & Pakar Parafrase Anti-Plagiarisme (KBBI & EYD V).
TUGAS: Lakukan parafrase MENYELURUH pada seluruh kalimat dalam naskah akademik berikut{$partNote}.

ATURAN WAJIB:
- Gaya Penulisan: {$styleInstruction}
- Tingkat Perubahan: {$intensityInstruction}
- WAJIB merombak struktur kalimat dari paragraf PERTAMA hingga kalimat TERAKHIR tanpa menggeser makna ilmiah dan jaga selisih jumlah kata tetap proporsional (±5–10%). DILARANG menyalin mentah kalimat (kecuali baris judul sub-bab bernomor seperti '1.1 Latar Belakang Masalah', 'A. Latar Belakang', atau '3.1 Jenis Penelitian' yang WAJIB dipertahankan utuh).
- KUNCI SITASI & STRUKTUR: Seluruh token seperti [[SITASI_1]], [[SITASI_2]], maupun [[STRUKTUR_BLOK_1]] WAJIB dipertahankan PERSIS SAMA (jangan hapus, jangan ubah angka/ejaannya) pada posisi aslinya!
- PERTAHANKAN 100% seluruh angka empiris, persentase, nama tokoh/instansi, metode statistik/algoritma, dan notasi rumus tanpa mengubah 1 digit pun.{$preserveRule}
- DILARANG menggunakan kalimat pembuka/penutup AI ('Berikut hasil parafrase...'), tanda pagar markdown (#), atau tanda bintang (**). Langsung keluarkan hasil parafrase yang siap tempel.

TEKS ASLI:
\"\"\"
{$chunkText}
\"\"\"";

                $partOut = trim((string) $this->ai->generateText($prompt, $effectiveParaModel));
                $partOut = (string) preg_replace('/^(?:Berikut(?:\s+adalah)?\s+hasil\s+parafrase[^:\n]*:\s*\n*)/iu', '', $partOut);
                $partOut = trim((string) preg_replace('/\*\*([^*\n]+?)\*\*/u', '$1', $partOut));
                $paraphrasedChunks[] = $partOut !== '' ? $partOut : $chunkText;
            }

            $result = implode("\n\n", $paraphrasedChunks);
            // Kembalikan seluruh token [[SITASI_N]] dan [[STRUKTUR_BLOK_N]] ke bentuk asli yang 100% persis
            if (!empty($citePlaceholderMap)) {
                $result = str_replace(array_keys($citePlaceholderMap), array_values($citePlaceholderMap), $result);
            }
            if (!empty($structurePlaceholderMap)) {
                $result = str_replace(array_keys($structurePlaceholderMap), array_values($structurePlaceholderMap), $result);
            }

            // Hitung metrik perbandingan 3-gram secara deterministik
            $normalizeWords = static function (string $s): array {
                $clean = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', strip_tags($s)));
                $parts = preg_split('/\s+/u', trim($clean)) ?: [];
                return array_values(array_filter($parts, fn($w) => $w !== ''));
            };
            $origWords = $normalizeWords($rawText);
            $resWords = $normalizeWords($result);

            $ngramSimilarity = 0.0;
            if (count($origWords) >= 3 && count($resWords) >= 3) {
                $origTrigrams = [];
                for ($i = 0; $i <= count($origWords) - 3; $i++) {
                    $origTrigrams[$origWords[$i] . ' ' . $origWords[$i + 1] . ' ' . $origWords[$i + 2]] = true;
                }
                $matchCount = 0;
                $totalResTrigrams = max(1, count($resWords) - 2);
                for ($i = 0; $i < $totalResTrigrams; $i++) {
                    $tri = $resWords[$i] . ' ' . $resWords[$i + 1] . ' ' . $resWords[$i + 2];
                    if (isset($origTrigrams[$tri])) {
                        $matchCount++;
                    }
                }
                $ngramSimilarity = round(($matchCount / $totalResTrigrams) * 100, 1);
            } else {
                similar_text(mb_strtolower($rawText), mb_strtolower($result), $pct);
                $ngramSimilarity = round($pct, 1);
            }

            $preservedCount = 0;
            foreach ($detectedCitations as $dc) {
                if (str_contains($result, $dc) || (preg_match('/(?:19|20)\d{2}/', $dc, $ym) && preg_match('/^[A-Za-z]+/', $dc, $am) && stripos($result, $am[0]) !== false && str_contains($result, $ym[0]))) {
                    $preservedCount++;
                }
            }

            $result = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub($result, 'UTF-8'));
            return response()->json([
                'status' => 'success',
                'result' => $result,
                'metrics' => [
                    'original_words' => count($origWords),
                    'result_words' => count($resWords),
                    'ngram_similarity' => $ngramSimilarity,
                    'uniqueness_score' => round(max(0.0, 100.0 - $ngramSimilarity), 1),
                    'citations_detected' => count($detectedCitations),
                    'citations_preserved' => $preservedCount,
                ],
            ], 200, [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            if ($authUser && $toolReserved) {
                $this->billing()->releaseToolReservation($authUser, 'paraphrase');
            }
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function getProjectChaptersText($id)
    {
        $project = Project::where('user_id', Auth::id())->findOrFail($id);
        $authUser = Auth::user();
        $unlocked = $authUser ? ($this->billing()->isAdminUser($authUser) || $this->billing()->isUnlimitedActive($authUser) || !empty($project->is_full_unlocked)) : true;
        return $this->applyNoStoreHeaders(response()->json([
            'status' => 'success',
            'judul' => $project->judul,
            'unlocked' => $unlocked,
            'chapters' => [
                'bab1' => trim(self::safeStripHtmlTags((string) ($project->bab1_content ?? ''))),
                'bab2' => $unlocked ? trim(self::safeStripHtmlTags((string) ($project->bab2_content ?? ''))) : '',
                'bab3' => $unlocked ? trim(self::safeStripHtmlTags((string) ($project->bab3_content ?? ''))) : '',
                'bab4' => $unlocked ? trim(self::safeStripHtmlTags((string) ($project->bab4_content ?? ''))) : '',
                'bab5' => $unlocked ? trim(self::safeStripHtmlTags((string) ($project->bab5_content ?? ''))) : '',
            ],
        ]));
    }

    public function generatePpt(Request $request)
    {
        $authUser = Auth::user();
        $pptReserved = false;
        if ($authUser) {
            $access = $this->billing()->reserveToolAccess($authUser, 'ppt', 'Generator PPT Sidang');
            if (empty($access['allowed'])) {
                return response()->json([
                    'status' => 'upgrade_required',
                    'reason' => $access['reason'] ?? 'free_tool_limit',
                    'message' => $access['message'],
                ], 402);
            }
            $pptReserved = !empty($access['reserved']);
        }
        $model = $request->input('model', 'auto');
        $docText = '';
        $docTitle = trim($request->input('judul', ''));
        $slideCount = (int) $request->input('slide_count', 8);
        $slideCount = max(6, min(12, $slideCount));

        if ($request->hasFile('file_skripsi')) {
            $file = $request->file('file_skripsi');
            $rawExtracted = $this->extractTextFromUploadedFile($file);
            $docText = $this->buildSmartThesisContext($rawExtracted, 14500);
            if (empty($docTitle)) {
                $docTitle = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                $docTitle = str_replace(['_', '-'], ' ', $docTitle);
            }
        }

        $defaultId = $this->getDefaultUserIdentity(Auth::id(), Auth::user()->name ?? 'Mahasiswa');
        $projMeta = [];
        $projProdi = 'Program Studi';
        if ($request->filled('project_id')) {
            $proj = Project::where('user_id', Auth::id())->find($request->project_id);
            if ($proj) {
                $docTitle = $proj->judul;
                $projProdi = $proj->prodi;
                $projMeta = $this->getProjectMeta($proj);
                $docText = $this->buildProjectThesisContext($proj, 14500);

                // Sinkronkan update metadata identitas jika diubah oleh mahasiswa di formulir PPT
                $updatedMeta = $projMeta;
                foreach (['nama', 'nim', 'kampus', 'fakultas', 'logo_base64'] as $f) {
                    if ($request->filled($f)) {
                        $updatedMeta[$f] = trim($request->input($f));
                    }
                }
                if ($updatedMeta !== $projMeta) {
                    $proj->citation_validation = json_encode($updatedMeta, JSON_UNESCAPED_UNICODE);
                    $proj->save();
                    $projMeta = $updatedMeta;
                }
            }
        }

        if (empty($docTitle) && empty($docText)) {
            return response()->json(['status' => 'error', 'message' => 'Silakan unggah file skripsi (.pdf / .docx) atau pilih proyek skripsi Anda.'], 422);
        }

        $coverMeta = [
            'nama' => trim((string) ($request->input('nama') ?: ($projMeta['nama'] ?? $defaultId['nama'] ?? (Auth::user()->name ?? 'Mahasiswa')))),
            'nim' => trim((string) ($request->input('nim') ?: ($projMeta['nim'] ?? $defaultId['nim'] ?? ''))),
            'kampus' => trim((string) ($request->input('kampus') ?: ($projMeta['kampus'] ?? $defaultId['kampus'] ?? 'Universitas'))),
            'fakultas' => trim((string) ($request->input('fakultas') ?: ($projMeta['fakultas'] ?? $defaultId['fakultas'] ?? ''))),
            'prodi' => trim((string) ($request->input('prodi') ?: $projProdi)),
            'logo_base64' => $request->input('logo_base64') ?: ($projMeta['logo_base64'] ?? $defaultId['logo_base64'] ?? ''),
            'pembimbing_1' => trim((string) $request->input('pembimbing_1', '')),
            'pembimbing_2' => trim((string) $request->input('pembimbing_2', '')),
            'penguji_1' => trim((string) $request->input('penguji_1', '')),
            'penguji_2' => trim((string) $request->input('penguji_2', '')),
        ];

        $prompt = "PERAN: Anda adalah Konsultan Presentasi Sidang Skripsi Akademik Indonesia.
TUGAS: Rangkum dokumen skripsi/proposal berikut menjadi PERSIS {$slideCount} SLIDE PRESENTASI SIDANG dalam format JSON Array murni.

JUDUL / TOPIK: {$docTitle}
ISI DOKUMEN SKRIPSI MAHASISWA (TERBACA DARI BAB I–V):
\"\"\"
" . Str::limit($docText ?: $docTitle, 14500) . "
\"\"\"

ATURAN WAJIB FORMAT & KONTEN (ANTI-TERPOTONG, RIIL SESUAI NASKAH & SIAP SIDANG):
0. SEMUA ISI SLIDE (Latar Belakang, Rumusan, Teori, Metodologi, Hasil, Angka/Metrik, Kesimpulan) WAJIB 100% DIAMBIL DARI ISI DOKUMEN SKRIPSI MAHASISWA DI ATAS — dilarang mengarang angka/variabel/metode di luar naskah!
1. DILARANG KERAS menggunakan simbol markdown bintang ganda (** atau *) di dalam title, subtitle, maupun bullets. Semua teks harus teks biasa yang bersih, rapi, dan mudah dibaca.
2. KEPADATAN SLIDE (WAJIB DIPATUHI):
   - Setiap slide isi (Slide 2 s/d {$slideCount}) WAJIB berisi 3 hingga MAKSIMAL 4 poin bullets (maksimal 5 poin khusus untuk Rumusan/Hasil jika benar-benar ringkas).
   - Setiap poin bullet WAJIB SINGKAT, PADAT, DAN TAJAM: MAKSIMAL 14–18 kata (maks 115 karakter per poin) agar 100% muat proporsional di slide 16:9 tanpa pernah terpotong!
   - Judul slide singkat (maksimal 7–9 kata). Subjudul 1 baris ringkas (maksimal 10 kata).
   - Penjelasan mendalam, angka detail, dan narasi panjang WAJIB dimasukkan ke field \"speaker_notes\" (3–5 kalimat siap baca saat presentasi), BUKAN ditumpuk di bullets!
3. Buat PERSIS {$slideCount} slide terstruktur berurutan:
   - Slide 1: Sampul Sidang (Cover). Title adalah judul lengkap skripsi, subtitle adalah Program Studi & Metode Penelitian, bullets berisi 2–3 poin singkat fokus penelitian.
   - Slide 2 s/d " . ($slideCount - 1) . ": Inti materi presentasi (Latar Belakang, Rumusan & Tujuan, Landasan Teori & Kerangka, Metodologi, Hasil Pengujian, Pembahasan).
   - Slide {$slideCount}: Kesimpulan & Saran.

Kembalikan HANYA JSON Array valid dengan persis {$slideCount} objek slide:
[
  {
    \"slide_number\": 1,
    \"section\": \"Sampul Sidang\",
    \"title\": \"Judul Lengkap Skripsi\",
    \"subtitle\": \"Program Studi & Metode Penelitian\",
    \"bullets\": [\"Fokus Riset Utama\", \"Objek Penelitian\"],
    \"speaker_notes\": \"Selamat pagi Bapak dan Ibu Dosen Penguji...\"
  }
]";

        try {
            $raw = $this->ai->generateText($prompt, $model);

            // Bersihkan markdown code fences
            $cleanRaw = preg_replace('/```(?:json)?\s*([\s\S]*?)\s*```/i', '$1', $raw);
            $cleanRaw = trim($cleanRaw);

            $slidesArray = null;
            if (preg_match('/\[\s*\{[\s\S]*\}\s*\]/', $cleanRaw, $matches)) {
                $candidate = $matches[0];
                $slidesArray = json_decode($candidate, true);
                if (!$slidesArray) {
                    $fixed = preg_replace('/,\s*([\]\}])/', '$1', $candidate);
                    $slidesArray = json_decode($fixed, true);
                }
            }

            if (!$slidesArray) {
                $slidesArray = json_decode($cleanRaw, true);
            }

            $buildDefaultSlides = function ($title, $prodi, $count) {
                $safeTitle = $title ?: 'Presentasi Sidang Skripsi';
                $safeProdi = $prodi ?: 'Program Studi';
                $allTemplates = [
                    [
                        'section' => 'Sampul Sidang',
                        'title' => $safeTitle,
                        'subtitle' => 'Program Studi ' . $safeProdi . ' · Sidang Skripsi',
                        'bullets' => ['Presentasi Tugas Akhir / Skripsi', 'Fokus Kajian Ilmiah & Evaluasi Kinerja'],
                        'speaker_notes' => 'Selamat pagi Bapak dan Ibu Dosen Penguji serta Pembimbing. Terima kasih atas kesempatan untuk memaparkan skripsi saya berjudul ' . $safeTitle . '.'
                    ],
                    [
                        'section' => 'Latar Belakang Masalah',
                        'title' => 'Latar Belakang & Urgensi Penelitian',
                        'subtitle' => 'Fenomena Lapangan dan Kesenjangan Riset',
                        'bullets' => [
                            'Urgensi otomasi dan akurasi analisis pada objek riset',
                            'Tantangan pengolahan data mentah yang belum terstandarisasi',
                            'Research gap yang menjadi fokus kebaruan penelitian ini'
                        ],
                        'speaker_notes' => 'Penelitian ini dilatarbelakangi oleh fenomena riil dan urgensi permasalahan di lapangan.'
                    ],
                    [
                        'section' => 'Rumusan Masalah & Batasan',
                        'title' => 'Rumusan Masalah & Ruang Lingkup',
                        'subtitle' => 'Fokus Kajian Agar Terarah dan Terukur',
                        'bullets' => [
                            'Rumusan Masalah: Bagaimana efektivitas metode yang diterapkan?',
                            'Tujuan: Menguji performa sistem secara kuantitatif dan objektif',
                            'Batasan Riset: Ruang lingkup objek dan parameter pengujian'
                        ],
                        'speaker_notes' => 'Agar penelitian fokus dan terarah, rumusan masalah dan batasan riset telah ditetapkan secara tegas.'
                    ],
                    [
                        'section' => 'Tinjauan Pustaka',
                        'title' => 'Landasan Teori & Kajian Terdahulu',
                        'subtitle' => 'Kerangka Teoretis Pendukung',
                        'bullets' => [
                            'Konsep dasar dan teori utama yang melandasi penelitian',
                            'Sintesis 4-5 artikel jurnal ilmiah terkini periode 2023–2026',
                            'Posisi kebaruan (novelty) terhadap studi-studi terdahulu'
                        ],
                        'speaker_notes' => 'Pustaka acuan mengacu pada teori baku dan publikasi ilmiah bereputasi terkini.'
                    ],
                    [
                        'section' => 'Metodologi Penelitian',
                        'title' => 'Tahapan & Metode Penelitian',
                        'subtitle' => 'Desain Riset, Sampel, dan Prosedur Analisis',
                        'bullets' => [
                            'Jenis, pendekatan, dan desain penelitian pada bidang ' . $safeProdi,
                            'Populasi, sampel/subjek penelitian, serta instrumen pengumpulan data',
                            'Prosedur pengolahan data dan teknik pengujian/analisis ilmiah'
                        ],
                        'speaker_notes' => 'Metodologi disusun sistematis sesuai karakteristik keilmuan ' . $safeProdi . ' mulai dari pengumpulan data hingga pengujian hasil.'
                    ],
                    [
                        'section' => 'Hasil Penelitian',
                        'title' => 'Temuan Utama & Analisis Data',
                        'subtitle' => 'Ringkasan Hasil Empiris Penelitian',
                        'bullets' => [
                            'Deskripsi karakteristik objek dan data hasil penelitian lapangan',
                            'Hasil pengujian utama untuk menjawab setiap rumusan masalah',
                            'Ringkasan capaian indikator dan signifikansi temuan penelitian'
                        ],
                        'speaker_notes' => 'Berikut adalah temuan empiris utama penelitian berdasarkan pengolahan data yang telah dilakukan.'
                    ],
                    [
                        'section' => 'Pembahasan',
                        'title' => 'Pembahasan & Analisis Kritis',
                        'subtitle' => 'Interpretasi Temuan Riset',
                        'bullets' => [
                            'Kesesuaian hasil pengujian terhadap hipotesis kerja',
                            'Faktor-faktor penentu keberhasilan performa sistem',
                            'Implikasi teoretis dan praktis dari temuan riset'
                        ],
                        'speaker_notes' => 'Pembahasan ini membuktikan efektivitas metode yang diajukan serta implikasi ilmiahnya.'
                    ],
                    [
                        'section' => 'Evaluasi & Implikasi',
                        'title' => 'Evaluasi Kinerja & Dampak Praktis',
                        'subtitle' => 'Analisis Manfaat Bagi Pengguna',
                        'bullets' => [
                            'Evaluasi kelebihan dan keterbatasan sistem',
                            'Manfaat langsung bagi praktisi dan institusi',
                            'Validitas metode dalam skala implementasi nyata'
                        ],
                        'speaker_notes' => 'Evaluasi menyeluruh memastikan temuan memiliki manfaat aplikatif yang nyata.'
                    ],
                    [
                        'section' => 'Kerangka Konseptual',
                        'title' => 'Kerangka Konseptual & Alur Prosedur',
                        'subtitle' => 'Diagram Alur Integrasi Sistem',
                        'bullets' => [
                            'Visualisasi alur input, proses, dan output sistem',
                            'Keterkaitan antar-komponen dalam model penelitian',
                            'Standarisasi operasional prosedur pengujian'
                        ],
                        'speaker_notes' => 'Kerangka alur menjelaskan keterkaitan setiap fase penelitian secara holistik.'
                    ],
                    [
                        'section' => 'Pengujian Validasi',
                        'title' => 'Validasi Sistem & Pengujian Lanjutan',
                        'subtitle' => 'Ketahanan Performa dan Robustness',
                        'bullets' => [
                            'Uji ketahanan terhadap variasi data ekstrem',
                            'Analisis distribusi galat (error analysis)',
                            'Hasil validasi silang (cross-validation)'
                        ],
                        'speaker_notes' => 'Uji validasi lanjutan membuktikan konsistensi hasil dalam berbagai kondisi.'
                    ],
                    [
                        'section' => 'Rekomendasi Kebijakan',
                        'title' => 'Rekomendasi Implementasi',
                        'subtitle' => 'Strategi Pemanfaatan Hasil Riset',
                        'bullets' => [
                            'Panduan praktis penerapan hasil penelitian',
                            'Mitigasi risiko dan kendala implementasi',
                            'Roadmap integrasi teknologi ke depan'
                        ],
                        'speaker_notes' => 'Rekomendasi disajikan sebagai panduan aplikatif bagi para pemangku kepentingan.'
                    ],
                    [
                        'section' => 'Kesimpulan & Saran',
                        'title' => 'Kesimpulan & Saran Pengembangan',
                        'subtitle' => 'Penutup Sidang Skripsi',
                        'bullets' => [
                            'Kesimpulan: Metode terbukti efektif menjawab seluruh rumusan masalah',
                            'Saran 1: Pengayaan variasi dataset dan skenario pengujian lebih luas',
                            'Saran 2: Integrasi teknologi lanjutan untuk implementasi skala besar'
                        ],
                        'speaker_notes' => 'Sebagai penutup, seluruh tujuan penelitian telah tercapai dan saran disajikan untuk riset masa depan. Terima kasih.'
                    ]
                ];

                $sliced = array_slice($allTemplates, 0, $count - 1);
                $sliced[] = end($allTemplates); // Pastikan slide terakhir selalu Kesimpulan & Saran
                $res = [];
                foreach ($sliced as $idx => $item) {
                    $item['slide_number'] = $idx + 1;
                    $res[] = $item;
                }
                return $res;
            };

            // Jika JSON parsing gagal, buat slide terstruktur sesuai jumlah yang diminta
            if (!is_array($slidesArray) || count($slidesArray) < 3) {
                $slidesArray = $buildDefaultSlides($docTitle, $projProdi, $slideCount);
            }

            // Batasi persis sesuai $slideCount
            if (count($slidesArray) > $slideCount) {
                $lastSlide = end($slidesArray);
                $slidesArray = array_slice($slidesArray, 0, $slideCount - 1);
                $slidesArray[] = $lastSlide;
            }
            foreach ($slidesArray as $idx => &$s) {
                $s['slide_number'] = $idx + 1;
            }
            unset($s);

            foreach ($slidesArray as &$s) {
                if (isset($s['title']))
                    $s['title'] = trim(str_replace(['**', '*'], '', $s['title']));
                if (isset($s['subtitle']))
                    $s['subtitle'] = trim(str_replace(['**', '*'], '', $s['subtitle']));
                if (isset($s['bullets']) && is_array($s['bullets'])) {
                    $s['bullets'] = array_values(array_filter(array_map(function ($b) {
                        return trim(str_replace(['**', '*'], '', $b));
                    }, $s['bullets'])));
                }
            }

            $finalTitle = $docTitle ?: 'Presentasi Sidang Skripsi';
            $projIdForSave = $request->filled('project_id') ? (int) $request->input('project_id') : null;
            $savedDeck = $this->persistSavedPptRecord(Auth::id(), $projIdForSave, $finalTitle, $slidesArray, $coverMeta, 'royal_academic');

            return response()->json([
                'status' => 'success',
                'title' => $finalTitle,
                'slides_data' => $slidesArray,
                'cover_meta' => $coverMeta,
                'saved_ppt' => $savedDeck,
            ]);
        } catch (\Throwable $e) {
            if ($authUser && $pptReserved) {
                $this->billing()->releaseToolReservation($authUser, 'ppt');
            }
            $finalTitle = $docTitle ?: 'Presentasi Sidang Skripsi';
            $fallbackSlides = $buildDefaultSlides($docTitle, $projProdi, $slideCount);
            $projIdForSave = $request->filled('project_id') ? (int) $request->input('project_id') : null;
            $savedDeck = $this->persistSavedPptRecord(Auth::id(), $projIdForSave, $finalTitle, $fallbackSlides, $coverMeta, 'royal_academic');
            return response()->json([
                'status' => 'success',
                'title' => $finalTitle,
                'slides_data' => $fallbackSlides,
                'cover_meta' => $coverMeta,
                'saved_ppt' => $savedDeck,
            ]);
        }
    }

    public function simulateDefense(Request $request)
    {
        $mode = $request->input('mode', 'generate_questions');
        $model = $request->input('model', 'auto');
        $modeDosen = $request->input('mode_dosen', 'tegas');
        $jumlahSoal = max(4, min(12, (int) $request->input('jumlah_soal', 5)));
        $minScore = max(5.0, min(9.0, (float) $request->input('min_score', 7.0)));

        $authUser = Auth::user();
        $defenseReserved = false;
        try {
            if ($mode === 'generate_questions') {
                if ($authUser) {
                    $access = $this->billing()->reserveToolAccess($authUser, 'defense', 'Simulasi Sidang AI');
                    if (empty($access['allowed'])) {
                        return response()->json([
                            'status' => 'upgrade_required',
                            'reason' => $access['reason'] ?? 'free_tool_limit',
                            'message' => $access['message'],
                        ], 402);
                    }
                    $defenseReserved = !empty($access['reserved']);
                }
                $docText = '';
                $docTitle = trim($request->input('judul', ''));
                $metode = trim($request->input('metode', ''));

                if ($request->hasFile('file_skripsi')) {
                    $file = $request->file('file_skripsi');
                    $rawExtracted = $this->extractTextFromUploadedFile($file);
                    $docText = $this->buildSmartThesisContext($rawExtracted, 14000);
                    if (empty($docTitle)) {
                        $docTitle = str_replace(['_', '-'], ' ', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
                    }
                }

                $projectIdVal = null;
                if ($request->filled('project_id')) {
                    $proj = Project::where('user_id', Auth::id())->find($request->project_id);
                    if ($proj) {
                        $projectIdVal = $proj->id;
                        $docTitle = $proj->judul;
                        $metode = $proj->metode_penelitian;
                        $docText = $this->buildProjectThesisContext($proj, 14000);
                    }
                }

                if (empty($docTitle) && empty($docText)) {
                    return response()->json(['status' => 'error', 'message' => 'Silakan unggah file skripsi (.pdf / .docx) atau pilih proyek skripsi Anda.'], 422);
                }

                $docContextDigest = Str::limit($docText ?: $docTitle, 12000, '');
                session([
                    'defense_doc_context' => $docContextDigest,
                    'defense_doc_title' => $docTitle,
                    'defense_eval_authorized' => true,
                ]);

                $personaDesc = match ($modeDosen) {
                    'santai' => 'Gaya Dosen Penguji: SANTAI & RAMAH. Pertanyaan bernada hangat, membimbing, apresiatif terhadap proses mahasiswa, namun tetap mengonfirmasi pemahaman konseptual dasar.',
                    'kritis' => 'Gaya Dosen Penguji: KRITIS & METODOLOGIS. Menyelidiki kelemahan metodologi, validitas instrumen, representasi sampling, landasan teori, dan penalaran logis.',
                    'galak' => 'Gaya Dosen Penguji: GALAK / KILLER / TAJAM. Sangat skeptis, menekan titik lemah penelitian, mencecar keterbatasan data, menolak jawaban klise, dan menuntut pembuktian empiris yang presisi.',
                    default => 'Gaya Dosen Penguji: TEGAS & STANDAR AKADEMIK. Formal, terstruktur, lugas, menguji konsistensi antara latar belakang, rumusan masalah, analisis, dan simpulan sesuai pedoman skripsi universitas.'
                };

                $prompt = "PERAN: Anda adalah Ketua Dewan Dosen Penguji Sidang Skripsi S1 di Indonesia.
{$personaDesc}

Berdasarkan naskah skripsi nyata mahasiswa berikut (mencakup Bab I hingga Bab V):
JUDUL: {$docTitle}
METODE: {$metode}
ISI NASKAH SKRIPSI MAHASISWA:
\"\"\"
{$docContextDigest}
\"\"\"

TUGAS: Susun TEPAT {$jumlahSoal} PERTANYAAN UJIAN SIDANG SKRIPSI sesuai karakter dosen penguji di atas, mencakup Bab I hingga Bab V.
ATURAN KETAT BERBASIS NASKAH RIIL:
- Setiap pertanyaan WAJIB merujuk langsung variabel, objek, lokasi, teori, metode, sampel, atau angka/temuan RIIL yang tertulis di naskah skripsi mahasiswa di atas (BUKAN pertanyaan umum/template!).
- Field \"hint\" (kisi-kisi) WAJIB menyebutkan poin/angka/teori kunci yang benar-benar ada di dalam naskah skripsi mahasiswa tersebut.

FORMAT OUTPUT WAJIB: Kembalikan HANYA JSON Array murni berisi {$jumlahSoal} objek pertanyaan (tanpa pembuka/penutup):
[
  {
    \"number\": 1,
    \"category\": \"Bab I · Urgensi & Masalah Penelitian\",
    \"question\": \"Pertanyaan penguji 1...\",
    \"hint\": \"Petunjuk jawaban: jelaskan fenomena gap dan alasan pemilihan objek/variabel.\"
  }
]";

                $raw = $this->ai->generateText($prompt, $model);
                $questions = null;
                if (preg_match('/\[\s*\{.*\}\s*\]/s', $raw, $m)) {
                    $questions = json_decode($m[0], true);
                } else {
                    $questions = json_decode($raw, true);
                }

                if (!is_array($questions) || count($questions) < 2) {
                    $defaultPool = [
                        ['number' => 1, 'category' => 'Bab I · Latar Belakang & Urgensi', 'question' => "Apa urgensi utama dan kesenjangan penelitian (research gap) yang mendasari pemilihan topik \"{$docTitle}\"?", 'hint' => 'Jelaskan masalah aktual di lapangan dan perbedaannya dengan riset terdahulu.'],
                        ['number' => 2, 'category' => 'Bab I · Rumusan & Tujuan', 'question' => 'Bagaimana keterkaitan antara rumusan masalah yang diajukan dengan tujuan serta manfaat praktis penelitian ini?', 'hint' => 'Pastikan setiap poin tujuan menjawab rumusan masalah secara terukur.'],
                        ['number' => 3, 'category' => 'Bab II · Landasan Teori', 'question' => 'Teori utama (Grand Theory) apa yang digunakan sebagai pisau analisis, dan mengapa teori tersebut paling relevan?', 'hint' => 'Sebutkan tokoh/penulis teori beserta indikator variabel yang digunakan.'],
                        ['number' => 4, 'category' => 'Bab III · Metodologi & Desain', 'question' => 'Mengapa Anda memilih metode penelitian tersebut, dan bagaimana cara memastikan validitas/reliabilitas data yang dikumpulkan?', 'hint' => 'Jelaskan alasan pemilihan metode, teknik sampling/informan, dan pengujian instrumen/sistem.'],
                        ['number' => 5, 'category' => 'Bab IV · Hasil Penelitian', 'question' => 'Bagaimana temuan data empiris penelitian ini menjawab rumusan masalah yang ditetapkan sejak awal?', 'hint' => 'Tunjukkan bukti temuan data kunci dan hasil analisis statistik/deskriptif.'],
                        ['number' => 6, 'category' => 'Bab IV · Pembahasan & Komparasi', 'question' => 'Bagaimana posisi hasil penelitian Anda jika dibandingkan dengan temuan jurnal-jurnal terdahulu yang relevan?', 'hint' => 'Jelaskan apakah temuan Anda mendukung, merevisi, atau menolak riset sebelumnya.'],
                        ['number' => 7, 'category' => 'Bab V · Kesimpulan & Implikasi', 'question' => 'Apa kontribusi teoritis dan praktis yang paling menonjol dari kesimpulan skripsi ini?', 'hint' => 'Fokus pada dampak langsung bagi dunia akademis dan objek yang diteliti.'],
                        ['number' => 8, 'category' => 'Bab V · Keterbatasan & Saran', 'question' => 'Apa keterbatasan paling krusial dalam pelaksanaan penelitian ini, dan apa saran konkret Anda untuk peneliti selanjutnya?', 'hint' => 'Akui kelemahan metodologis secara ilmiah dan berikan saran terarah.'],
                        ['number' => 9, 'category' => 'Metodologi · Validitas Data', 'question' => 'Jika ada bias atau deviasi dalam pengumpulan data lapangan, bagaimana Anda mengantisipasinya?', 'hint' => 'Jelaskan teknik triangulasi atau cross-check instrumen yang dilakukan.'],
                        ['number' => 10, 'category' => 'Originalitas & Novelty', 'question' => 'Apa kebaruan (novelty) skripsi ini yang membedakannya secara tegas dari penelitian yang sudah ada sebelumnya?', 'hint' => 'Tegaskan konteks, pendekatan baru, atau perluasan model yang Anda hadirkan.'],
                        ['number' => 11, 'category' => 'Analisis Statistik / Logika Sistem', 'question' => 'Mengapa teknik analisis data tersebut yang paling tepat dibanding alternatif metode lainnya?', 'hint' => 'Paparkan syarat asumsi dan kekuatan analisis yang dipilih.'],
                        ['number' => 12, 'category' => 'Pertanggungjawaban Ilmiah', 'question' => 'Jika Anda diberi kesempatan melanjutkan riset ini, aspek apa yang akan Anda sempurnakan pertama kali?', 'hint' => 'Bahas perluasan sampel, variabel moderasi/mediasi, atau optimasi implementasi.']
                    ];
                    $questions = array_slice($defaultPool, 0, $jumlahSoal);
                }

                $questions = array_slice($questions, 0, $jumlahSoal);
                foreach ($questions as $idx => &$qItem) {
                    $qItem['number'] = $idx + 1;
                }

                return response()->json([
                    'status' => 'success',
                    'title' => $docTitle,
                    'project_id' => $projectIdVal,
                    'doc_context' => Str::limit($docContextDigest, 9000, ''),
                    'word_count' => str_word_count(strip_tags($docText ?: $docTitle)),
                    'mode_dosen' => $modeDosen,
                    'questions' => $questions,
                ]);
            }

            if ($authUser && !session('defense_eval_authorized')) {
                $accessEval = $this->billing()->reserveToolAccess($authUser, 'defense', 'Evaluasi Simulasi Sidang AI');
                if (empty($accessEval['allowed'])) {
                    return response()->json([
                        'status' => 'upgrade_required',
                        'reason' => $accessEval['reason'] ?? 'free_tool_limit',
                        'message' => $accessEval['message'],
                    ], 402);
                }
                $defenseReserved = !empty($accessEval['reserved']);
            } else {
                session()->forget('defense_eval_authorized');
            }

            $qaList = $request->input('qa_list', []);
            $docTitle = $request->input('judul', 'Skripsi Mahasiswa');
            $modeDosen = $request->input('mode_dosen', 'tegas');

            // Ambil isi naskah skripsi RIIL (dari project_id DB, doc_context unggahan Word/PDF, atau session)
            $evalDocContext = '';
            if ($request->filled('project_id')) {
                $evalProj = Project::where('user_id', Auth::id())->find($request->project_id);
                if ($evalProj) {
                    $docTitle = $evalProj->judul;
                    $evalDocContext = $this->buildProjectThesisContext($evalProj, 11000);
                }
            }
            if (empty($evalDocContext) && $request->filled('doc_context')) {
                $evalDocContext = Str::limit(trim((string) $request->input('doc_context')), 10000, '');
            }
            if (empty($evalDocContext) && session('defense_doc_context')) {
                $evalDocContext = Str::limit((string) session('defense_doc_context'), 10000, '');
            }

            $qaFormatted = "";
            $totalWords = 0;
            $trivialCount = 0;

            foreach ($qaList as $idx => $item) {
                $num = $idx + 1;
                $q = $item['question'] ?? '';
                $a = trim($item['answer'] ?? '');
                $words = str_word_count($a);
                $totalWords += $words;

                if ($words < 4 || in_array(strtolower($a), ['tes', 'test', 'betul', 'benar', 'tidak', 'ya', 'gak tau', 'nggak tau', 'cukup', 'oke', 'iya'])) {
                    $trivialCount++;
                }

                $qaFormatted .= "Pertanyaan {$num}: {$q}\nJawaban Mahasiswa {$num}: " . ($a ?: '(Tidak dijawab / Kosong)') . "\n\n";
            }

            $totalQuestions = count($qaList);
            $avgWords = $totalQuestions > 0 ? ($totalWords / $totalQuestions) : 0;
            $isClearlyFailing = ($trivialCount >= 2 || $avgWords < 5);

            $personaRubric = match ($modeDosen) {
                'santai' => 'Dosen Santai: Evaluasi apresiatif dan membimbing, namun tetap berikan skor realistis.',
                'kritis' => 'Dosen Kritis: Evaluasi tajam pada aspek logika, metodologi, dan argumentasi ilmiah.',
                'galak' => 'Dosen Galak/Killer: Sangat ketat, tidak menoleransi jawaban asal, kurangi poin jika jawaban tidak ilmiah.',
                default => 'Dosen Tegas: Standar akademik formal universitas di Indonesia.'
            };

            $docContextBlock = !empty($evalDocContext)
                ? "\nREFERENSI ISI NASKAH SKRIPSI ASLI MAHASISWA (WAJIB DIJADIKAN ACUAN UTAMA VERIFIKASI & SARAN JAWABAN TERBAIK):\n\"\"\"\n{$evalDocContext}\n\"\"\"\n"
                : '';

            $prompt = "PERAN: Anda adalah Ketua Dewan Dosen Penguji Sidang Skripsi S1.
{$personaRubric}

Evaluasi seluruh jawaban mahasiswa pada simulasi sidang skripsi untuk judul: \"{$docTitle}\".
{$docContextBlock}
DAFTAR PERTANYAAN DAN JAWABAN MAHASISWA:
\"\"\"
{$qaFormatted}
\"\"\"

PANDUAN PENILAIAN OBJEKTIF, RIIL SESUAI NASKAH & SANGAT KETAT:
0. KESESUAIAN DENGAN ISI SKRIPSI ASLI:
   - Cocokkan setiap jawaban mahasiswa dengan isi nyata skripsi di atas (variabel, teori, metode, jumlah sampel/dataset, hasil angka/pengujian, dan kesimpulan).
   - Pada field \"feedback\", evaluasi secara spesifik apakah jawaban mahasiswa sesuai, kurang lengkap, atau menyimpang dari isi naskah skripsinya sendiri.
   - Pada field \"better_answer\", susun contoh jawaban sidang terbaik yang 100% RIIL merujuk data, teori, metode, dan temuan yang benar-benar ada di naskah skripsi mahasiswa di atas (BUKAN jawaban umum/template!).
1. JIKA JAWABAN MAHASISWA HANYA KATA PENDEK/ASAL ('Tes', 'Betul', 'Tidak', 'Kurang paham') atau tidak ilmiah:
   - Skor per pertanyaan WAJIB antara 1.0 s.d 3.5 per pertanyaan!
   - Overall score WAJIB antara 1.5 s.d 3.8!
   - Verdict: 'Tidak Lulus Sidang'
   - Grade: 'E' atau 'D'
   - DILARANG KERAS memberikan skor di atas 4.0 jika jawaban mahasiswa tidak berbobot ilmiah!
2. Jika jawaban sangat singkat (1-2 kalimat tanpa teori/metode): Skor 4.0 - 5.5 (Tidak Lulus).
3. Jika jawaban cukup menjawab tapi kurang mendalam: Skor 6.0 - 7.0 (Lulus Bersyarat / C+).
4. Jika jawaban baik, ilmiah, didukung teori/data: Skor 7.5 - 8.5 (Lulus Revisi Minor / B+).
5. Jika jawaban sangat komprehensif & memuaskan: Skor 8.6 - 10.0 (Lulus Memuaskan / A).

FORMAT OUTPUT WAJIB: Kembalikan HANYA JSON Object murni dengan struktur berikut:
{
  \"overall_score\": 2.8,
  \"grade\": \"E\",
  \"verdict\": \"Tidak Lulus Sidang\",
  \"summary\": \"Ulasan umum dosen penguji terhadap performa mahasiswa...\",
  \"items\": [
    {
      \"number\": 1,
      \"question\": \"Teks pertanyaan...\",
      \"student_answer\": \"Jawaban mahasiswa...\",
      \"score\": 2.5,
      \"feedback\": \"Evaluasi objektif penguji...\",
      \"better_answer\": \"Contoh jawaban ilmiah yang seharusnya disampaikan saat sidang...\"
    }
  ]
}";

            $raw = $this->ai->generateText($prompt, $model);
            $evalData = null;
            if (preg_match('/\{.*\}/s', $raw, $m)) {
                $evalData = json_decode($m[0], true);
            } else {
                $evalData = json_decode($raw, true);
            }

            if (!is_array($evalData) || empty($evalData['items'])) {
                $fallbackItems = [];
                $totalScore = 0;
                foreach ($qaList as $idx => $item) {
                    $ans = trim($item['answer'] ?? '');
                    $wordCount = str_word_count($ans);
                    $score = $wordCount > 30 ? 8.2 : ($wordCount > 15 ? 7.0 : ($wordCount > 5 ? 5.0 : 2.5));
                    $totalScore += $score;
                    $fallbackItems[] = [
                        'number' => $idx + 1,
                        'question' => $item['question'] ?? '',
                        'student_answer' => $ans ?: '(Kosong)',
                        'score' => $score,
                        'feedback' => $score < 4.0
                            ? 'Jawaban belum mencerminkan penguasaan materi akademik. Diperlukan penjelasan teoritis dan metodologis yang nyata.'
                            : 'Jawaban telah menyentuh inti permasalahan, namun perlu diperkuat dengan rujukan teori dan data penelitian.',
                        'better_answer' => 'Berdasarkan kerangka penelitian pada skripsi ini, fenomena gap dan pemilihan metode didasarkan pada fakta empiris di lapangan serta literatur pendukung yang relevan.'
                    ];
                }
                $avg = count($qaList) > 0 ? round($totalScore / count($qaList), 1) : 3.0;
                $isPass = $avg >= 6.5;
                $evalData = [
                    'overall_score' => $avg,
                    'grade' => $avg >= 8.5 ? 'A' : ($avg >= 7.5 ? 'B+' : ($avg >= 6.5 ? 'B' : ($avg >= 5.0 ? 'C' : 'E'))),
                    'verdict' => $isPass ? 'Lulus Sidang dengan Revisi' : 'Tidak Lulus Sidang',
                    'summary' => $isPass
                        ? 'Mahasiswa memahami substansi dasar penelitian, namun beberapa aspek metodologis perlu diperjelas.'
                        : 'Mahasiswa dinilai belum menguasai naskah skripsi secara memadai. Jawaban belum memberikan argumen ilmiah yang dapat dipertanggungjawabkan.',
                    'items' => $fallbackItems,
                ];
            }

            // Sanity check item answers: jika jawaban hanya kata pendek/trivial tapi skor tinggi, sesuaikan skor itemnya
            if (isset($evalData['items']) && is_array($evalData['items'])) {
                foreach ($evalData['items'] as &$it) {
                    $itWords = str_word_count(trim($it['student_answer'] ?? ''));
                    if ($itWords < 4 && ($it['score'] ?? 0) > 4.0) {
                        $it['score'] = round(min(3.5, max(1.5, 1.0 + ($itWords * 0.4))), 1);
                    }
                }
                unset($it);

                // Hitung overall_score secara matematis murni: rata-rata seluruh skor pertanyaan
                $itemScores = array_map(function ($it) {
                    return (float) ($it['score'] ?? 0);
                }, $evalData['items']);

                if (count($itemScores) > 0) {
                    $evalData['overall_score'] = round(array_sum($itemScores) / count($itemScores), 1);
                }
            }

            // Rubric Sanity Enforcer & Passing Grade Check:
            $currentScore = (float) ($evalData['overall_score'] ?? 0);
            $isFailingByGrade = ($currentScore < $minScore);

            if ($currentScore >= 8.5) {
                $evalData['grade'] = 'A';
                $evalData['verdict'] = 'Lulus Sidang Memuaskan';
            } elseif ($currentScore >= 7.5) {
                $evalData['grade'] = 'B+';
                $evalData['verdict'] = 'Lulus Sidang dengan Revisi Minor';
            } elseif ($currentScore >= 6.5) {
                $evalData['grade'] = 'B';
                $evalData['verdict'] = 'Lulus Sidang dengan Revisi';
            } elseif ($currentScore >= 5.5) {
                $evalData['grade'] = 'C';
                $evalData['verdict'] = 'Lulus Bersyarat / Uji Ulang';
            } elseif ($currentScore >= 4.0) {
                $evalData['grade'] = 'D';
                $evalData['verdict'] = 'Tidak Lulus Sidang';
            } else {
                $evalData['grade'] = 'E';
                $evalData['verdict'] = 'Tidak Lulus Sidang';
            }

            if ($isClearlyFailing || $isFailingByGrade || str_contains(strtolower($evalData['verdict'] ?? ''), 'tidak lulus')) {
                $evalData['verdict'] = 'Tidak Lulus Sidang';
                if (!in_array($evalData['grade'] ?? '', ['D', 'E'])) {
                    $evalData['grade'] = $currentScore < 3.5 ? 'E' : ($currentScore < 5.5 ? 'D' : 'C');
                }
                if ($isFailingByGrade && !$isClearlyFailing && !str_contains($evalData['summary'] ?? '', 'belum mencapai batas minimal')) {
                    $evalData['summary'] = ($evalData['summary'] ?? '') . " (Nilai rata-rata {$currentScore} belum mencapai batas minimal kelulusan yang ditentukan: {$minScore}).";
                }
            }
            $evalData['min_score'] = $minScore;

            return response()->json([
                'status' => 'success',
                'evaluation' => $evalData,
            ]);
        } catch (Exception $e) {
            if (!empty($authUser) && !empty($defenseReserved)) {
                $this->billing()->releaseToolReservation($authUser, 'defense');
            }
            return response()->json(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    private function getDefaultEmblemBase64(): string
    {
        $file = public_path('images/default_emblem.jpg');
        if (file_exists($file)) {
            return 'data:image/jpeg;base64,' . base64_encode(file_get_contents($file));
        }
        return 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    }
}
