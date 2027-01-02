<?php

namespace Tests\Feature;

use App\Http\Controllers\GeneratorController;
use App\Models\Project;
use App\Models\User;
use App\Services\BillingService;
use App\Services\StatisticsEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;
use ZipArchive;

class AuditUpgradesTest extends TestCase
{
    use RefreshDatabase;

    public function test_safe_strip_html_tags_preserves_clinical_and_statistical_inequalities(): void
    {
        $raw = '<p>Tekanan darah sistolik <90 mmHg, kadar albumin <3,5 g/dL, serta nilai p <0,05 dan p < 0,001 menunjukkan hubungan bermakna.</p><script>alert(1)</script>';
        $cleaned = GeneratorController::safeStripHtmlTags($raw);

        $this->assertStringContainsString('<90 mmHg', $cleaned);
        $this->assertStringContainsString('<3,5 g/dL', $cleaned);
        $this->assertStringContainsString('<0,05', $cleaned);
        $this->assertStringNotContainsString('<p>', $cleaned);
        $this->assertStringNotContainsString('<script>', $cleaned);
    }

    public function test_farmasi_accidental_qualitative_mismatch_normalizes_and_uses_non_it_rectangular_diagram(): void
    {
        $judul = 'Kombinasi NLR dan Skor CURB-65 sebagai Prediktor Mortalitas Pasien Pneumonia Komunitas';
        $normalized = GeneratorController::normalizeAccidentalMethodMismatch(
            'S1 Farmasi',
            $judul,
            'Kualitatif (Studi Kasus / Deskriptif)'
        );

        $this->assertStringContainsString('Observasional Analitik', $normalized);
        $this->assertFalse(GeneratorController::isEngineeringOrItFlowchartDomain('S1 Farmasi', $judul, $normalized));
        $this->assertTrue(GeneratorController::isEngineeringOrItFlowchartDomain('Teknik Informatika', 'Klasifikasi Citra Daun Padi Menggunakan CNN', 'R&D / Sistem IT'));

        $rawNodes = [
            'Mulai',
            'Pengumpulan Data Rekam Medis Pasien CAP',
            'Pemeriksaan Nilai NLR dan Skor CURB-65',
            'Uji Hipotesis Signifikan?',
            'Selesai',
        ];
        $ctrl = app(GeneratorController::class);
        $rmPrep = new ReflectionMethod($ctrl, 'prepareAcademicDiagramNodes');
        $rmPrep->setAccessible(true);
        [$cleanNodes, $decisionIdx] = $rmPrep->invoke($ctrl, $rawNodes, false, false);

        $this->assertNotContains('Mulai', $cleanNodes);
        $this->assertNotContains('Selesai', $cleanNodes);
        $this->assertSame(-1, $decisionIdx);
    }

    public function test_journal_query_preserves_short_medical_and_tech_acronyms(): void
    {
        $ctrl = app(GeneratorController::class);
        $rm = new ReflectionMethod($ctrl, 'buildJournalSearchQuery');
        $rm->setAccessible(true);

        $q = $rm->invoke($ctrl, 'Kombinasi NLR dan Skor CURB-65 sebagai Prediktor Mortalitas Pasien Pneumonia Komunitas', 6);
        $this->assertStringContainsString('NLR', $q);
        $this->assertStringContainsString('CURB-65', $q);
        $this->assertStringContainsString('Pneumonia', $q);
    }

    public function test_all_campus_subchapter_numbering_formats_and_page_number_positions_work_in_docx(): void
    {
        $user = User::factory()->create(['plan_code' => 'free']);
        app(BillingService::class)->activatePackageForUser($user, 'starter');
        $user->refresh();

        // Buat proyek dengan format Sulsel: Penomoran A., Spasi 2.0, Posisi Bawah Tengah, Romawi Kecil + Arab
        $res = $this->actingAs($user)->post('/project/start', [
            'judul' => 'Pengaruh Kualitas Pelayanan Kefarmasian terhadap Kepuasan Pasien Rawat Jalan di Puskesmas Tamalanrea Makassar',
            'prodi' => 'S1 Farmasi',
            'kampus' => 'Universitas Hasanuddin',
            'fakultas' => 'Fakultas Farmasi',
            'metode_penelitian' => 'Kuantitatif',
            'sumber_referensi' => ['Umum', 'Terindeks Sinta'],
            'format_nomor' => 'A.',
            'line_spacing' => '2.0',
            'posisi_nomor_halaman' => 'bawah_tengah',
            'format_nomor_halaman' => 'romawi_kecil_arab',
        ]);

        $project = Project::where('user_id', $user->id)->latest('id')->firstOrFail();
        $res->assertRedirect(route('app.index', ['id' => $project->id]));

        $meta = json_decode((string) $project->citation_validation, true);
        $this->assertSame('A.', $meta['format_nomor']);
        $this->assertSame('bawah_tengah', $meta['posisi_nomor_halaman']);
        $this->assertSame('2.0', $meta['doc_format']['line_spacing']);

        // Uji konversi otomatis 1.1 -> A. pada enforceChapterQualityAutomatically
        $ctrl = app(GeneratorController::class);
        $enforce = new ReflectionMethod($ctrl, 'enforceChapterQualityAutomatically');
        $enforce->setAccessible(true);
        $sampleBab1 = "1.1 Latar Belakang Masalah\nTekanan darah <90 mmHg dan nilai *cross-sectional* diuji pada p <0,05 (Tomlinson, 2014; Marlina, 2024).\n\n1.2 Rumusan Masalah\n1. Bagaimana pengaruh pelayanan terhadap kepuasan pasien?";
        $converted = $enforce->invoke($ctrl, $sampleBab1, 'bab1', $project);

        $this->assertStringContainsString('A. Latar Belakang Masalah', $converted);
        $this->assertStringContainsString('B. Rumusan Masalah', $converted);

        $project->is_full_unlocked = true;
        $project->bab1_content = $converted;
        $project->daftar_pustaka = "MALIK, S. H. S. (2024). Hubungan nilai neutrofil limfosit rasio pasien pneumonia. *Jurnal Penyakit Dalam Indonesia*, *13*(1), 32-40. https://doi.org/10.7454/jpdi.v13i1.1714";
        $project->save();

        // Download DOCX & inspeksi XML internal
        $dl = $this->actingAs($user)->post(route('app.downloadDocx', ['id' => $project->id]), [
            'page_num_position' => 'bawah_tengah',
            'page_num_format' => 'romawi_kecil_arab',
            'line_spacing' => '2.0',
        ]);
        $dl->assertOk();
        $docxPath = $dl->getFile()->getPathname();

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($docxPath) === true);
        $docXml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        // Tanda <90 mmHg dan <0,05 TIDAK terpotong, *cross-sectional* & nama jurnal ter-render miring (<w:i w:val="1"/>), MALIK jadi Malik, spasi 2.0 (w:line="480"), dan tidak ada oddPage blank break
        $this->assertStringContainsString('&lt;90 mmHg', $docXml);
        $this->assertStringContainsString('&lt;0,05', $docXml);
        $this->assertStringContainsString('cross-sectional', $docXml);
        $this->assertStringContainsString('<w:i w:val="1"/>', $docXml);
        $this->assertStringContainsString('Jurnal Penyakit Dalam Indonesia', $docXml);
        $this->assertStringContainsString('Malik, S. H. S.', $docXml);
        $this->assertStringNotContainsString('MALIK, S. H. S.', $docXml);
        $this->assertStringContainsString('w:line="480"', $docXml);
        $this->assertStringContainsString('w:fmt="lowerRoman" w:start="2"', $docXml);
        $this->assertStringContainsString('w:fmt="decimal" w:start="1"', $docXml);
        $this->assertStringNotContainsString('w:val="oddPage"', $docXml);
        // Karena posisi bawah_tengah untuk semua halaman, tidak ada titlePg (differentFirstPageHeaderFooter)
        $this->assertStringNotContainsString('<w:titlePg', $docXml);

        // Uji mode kampus kedua: Awal Bab Bawah Tengah + Lanjutan Kanan Atas & Romawi Kapital (II, III)
        $dlHybrid = $this->actingAs($user)->post(route('app.downloadDocx', ['id' => $project->id]), [
            'page_num_position' => 'awal_bawah_lanjutan_kanan_atas',
            'page_num_format' => 'romawi_besar_arab',
            'line_spacing' => '1.5',
        ]);
        $dlHybrid->assertOk();
        $zip2 = new ZipArchive();
        $this->assertTrue($zip2->open($dlHybrid->getFile()->getPathname()) === true);
        $docXml2 = (string) $zip2->getFromName('word/document.xml');
        $zip2->close();
        $this->assertStringContainsString('w:fmt="upperRoman" w:start="2"', $docXml2);
        $this->assertStringContainsString('<w:titlePg', $docXml2);
    }

    public function test_free_user_cannot_bypass_bab2_via_save_chapter_and_sync_state_supports_known_hash(): void
    {
        $freeUser = User::factory()->create([
            'plan_code' => 'free',
        ]);
        $project = Project::create([
            'user_id' => $freeUser->id,
            'judul' => 'Analisis Pengaruh Motivasi Belajar terhadap Prestasi Akademik Siswa',
            'prodi' => 'Pendidikan Ekonomi',
            'metode_penelitian' => 'Kuantitatif',
            'bab1_content' => '1.1 Latar Belakang Masalah' . "\n" . str_repeat('Paragraf akademik teruji (Santoso, 2024). ', 10),
        ]);

        // Free user boleh simpan editan Bab I, tapi ditolak 402 jika mencoba menyuntikkan Bab II
        $okBab1 = $this->actingAs($freeUser)->postJson("/project/{$project->id}/save-chapter", [
            'chapter' => 'bab1',
            'content' => $project->bab1_content,
        ]);
        $okBab1->assertOk();

        $blockedBab2 = $this->actingAs($freeUser)->postJson("/project/{$project->id}/save-chapter", [
            'chapter' => 'bab2',
            'content' => '2.1 Landasan Teori suntikan manual.',
        ]);
        $blockedBab2->assertStatus(402);

        // Sync-state awal mengembalikan state_hash, dan panggilan berikutnya dengan known_hash mengembalikan 'unchanged' ringan
        $sync1 = $this->actingAs($freeUser)->getJson("/project/{$project->id}/sync-state");
        $sync1->assertOk()->assertJson(['status' => 'success']);
        $hash = $sync1->json('state_hash');
        $this->assertNotEmpty($hash);

        $sync2 = $this->actingAs($freeUser)->getJson("/project/{$project->id}/sync-state?known_hash={$hash}");
        $sync2->assertOk()->assertJson([
            'status' => 'unchanged',
            'state_hash' => $hash,
        ]);
    }

    public function test_statistics_2x2_chisquare_includes_yates_fisher_exact_and_odds_ratio(): void
    {
        $engine = app(StatisticsEngineService::class);
        $columns = ['Kelompok_NLR', 'Luaran_Klinis'];
        $rows = [
            ['Kelompok_NLR' => 'Tinggi', 'Luaran_Klinis' => 'Meninggal'],
            ['Kelompok_NLR' => 'Tinggi', 'Luaran_Klinis' => 'Meninggal'],
            ['Kelompok_NLR' => 'Tinggi', 'Luaran_Klinis' => 'Meninggal'],
            ['Kelompok_NLR' => 'Tinggi', 'Luaran_Klinis' => 'Meninggal'],
            ['Kelompok_NLR' => 'Tinggi', 'Luaran_Klinis' => 'Hidup'],
            ['Kelompok_NLR' => 'Rendah', 'Luaran_Klinis' => 'Meninggal'],
            ['Kelompok_NLR' => 'Rendah', 'Luaran_Klinis' => 'Hidup'],
            ['Kelompok_NLR' => 'Rendah', 'Luaran_Klinis' => 'Hidup'],
            ['Kelompok_NLR' => 'Rendah', 'Luaran_Klinis' => 'Hidup'],
            ['Kelompok_NLR' => 'Rendah', 'Luaran_Klinis' => 'Hidup'],
            ['Kelompok_NLR' => 'Rendah', 'Luaran_Klinis' => 'Hidup'],
            ['Kelompok_NLR' => 'Rendah', 'Luaran_Klinis' => 'Hidup'],
        ];

        $res = $engine->analyze($columns, $rows, 'chisquare', [
            'cat_a' => 'Kelompok_NLR',
            'cat_b' => 'Luaran_Klinis',
            'alpha' => 0.05,
        ]);

        $table2Rows = $res['tables'][1]['rows'] ?? [];
        $statNames = implode(' | ', array_column($table2Rows, 0));
        $this->assertStringContainsString('Continuity Correction (Yates', $statNames);
        $this->assertStringContainsString("Fisher's Exact Test", $statNames);
        $this->assertStringContainsString('Odds Ratio (OR)', $statNames);
    }

    public function test_english_translation_and_multi_citation_preservation(): void
    {
        $en = GeneratorController::translateAcademicIndonesianToEnglish(
            'Implementasi Strategi Pembelajaran Berdiferensiasi pada Mata Pelajaran Pendidikan Agama Islam'
        );
        $this->assertStringContainsString('Differentiated Instruction', $en);
        $this->assertStringContainsString('Islamic Religious Education', $en);

        $ctrl = app(GeneratorController::class);
        $ext = new ReflectionMethod($ctrl, 'extractInTextCitations');
        $ext->setAccessible(true);
        $cites = $ext->invoke($ctrl, 'Strategi ini mengacu pada teori diferensiasi (Tomlinson, 2014; Marlina, 2019, hlm. 42) dan pedoman klinis (Lim et al., 2003).');
        $joined = implode(' | ', $cites);
        $this->assertStringContainsString('Tomlinson', $joined);
        $this->assertStringContainsString('Marlina', $joined);
        $this->assertStringContainsString('Lim', $joined);

        $cleanDp = new ReflectionMethod($ctrl, 'cleanDaftarPustaka');
        $cleanDp->setAccessible(true);
        $dpOut = $cleanDp->invoke(
            $ctrl,
            "Tomlinson, C. A. (2014). *The differentiated classroom: Responding to the needs of all learners*. ASCD.\nMarlina. (2019). *Panduan pelaksanaan model pembelajaran berdiferensiasi di sekolah inklusif*. UNP Press.\nFiktifLama, A. (2012). Buku tidak dikutip. Penerbit.",
            '2023',
            'APA 7th',
            $cites
        );
        // Karya klasik yang benar-benar dikutip dalam naskah (Tomlinson 2014 & Marlina 2019) TIDAK dihapus, sedangkan karya lama yang tidak dikutip tetap disaring
        $this->assertStringContainsString('Tomlinson, C. A. (2014)', $dpOut);
        $this->assertStringContainsString('Marlina. (2019)', $dpOut);
        $this->assertStringNotContainsString('FiktifLama', $dpOut);
    }

    public function test_all_views_render_cleanly_inline_javascript_has_zero_syntax_errors_and_pdf_exports(): void
    {
        $user = User::factory()->create(['plan_code' => 'free']);
        app(BillingService::class)->activatePackageForUser($user, 'starter');
        $user->refresh();

        $project = Project::create([
            'user_id' => $user->id,
            'judul' => 'Kombinasi NLR dan Skor CURB-65 sebagai Prediktor Mortalitas Pasien Pneumonia Komunitas',
            'prodi' => 'S1 Farmasi',
            'metode_penelitian' => 'Observasional Analitik (Cross-Sectional / Kohort / Klinis)',
            'is_full_unlocked' => true,
            'bab1_content' => "A. Latar Belakang Masalah\nPasien dengan tekanan darah <90 mmHg dianalisis menggunakan desain *cross-sectional* (Aini et al., 2024).\n\nB. Rumusan Masalah\n1. Apakah kombinasi NLR dan skor CURB-65 berhubungan signifikan terhadap mortalitas?",
            'bab2_content' => "A. Landasan Teori\nTabel 2.1 Penelitian Terdahulu\n| No | Peneliti | Judul | Metode | Hasil |\n|---|---|---|---|---|\n| 1 | Aini et al. (2024) | Pneumonia Komunitas | Kohort | p < 0,05 |",
            'bab3_content' => "A. Desain Penelitian\nGambar 3.1 Bagan Alur Prosedur Penelitian\n```\n[Perizinan Etik RS]\n↓\n[Pengambilan Rekam Medis Pasien CAP]\n↓\n[Analisis ROC dan Regresi Logistik]\n```",
            'daftar_pustaka' => "Aini, N., & Riyatno, I. (2024). Pneumonia komunitas. *Jurnal Kesehatan*, *2*(1), 51-62. https://doi.org/10.20885/bikkm.vol2",
            'citation_validation' => json_encode([
                'kampus' => 'Universitas Hasanuddin',
                'fakultas' => 'Fakultas Farmasi',
                'format_nomor' => 'A.',
                'posisi_nomor_halaman' => 'bawah_tengah',
                'format_nomor_halaman' => 'romawi_kecil_arab',
                'doc_format' => [
                    'font' => 'times',
                    'line_spacing' => '2.0',
                    'page_num_position' => 'bawah_tengah',
                    'page_num_format' => 'romawi_kecil_arab',
                    'top' => '4', 'left' => '4', 'bottom' => '3', 'right' => '3',
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        // 1. Render halaman publik & terautentikasi utama
        $this->get('/')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/register')->assertOk();
        $paketHtml = $this->actingAs($user)->get(route('billing.plans'))->assertOk()->getContent();
        $preGenHtml = $this->actingAs($user)->get(route('app.create'))->assertOk()->getContent();
        $genHtml = $this->actingAs($user)->get(route('app.index', ['id' => $project->id]))->assertOk()->getContent();
        $toolsHtml = $this->actingAs($user)->get(route('tools.hub'))->assertOk()->getContent();

        // 2. Ekstrak seluruh inline <script> dari Blade yang sudah ter-render dan uji syntax JavaScript via node --check
        $nodeBin = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($nodeBin !== '') {
            $pagesToCheckJs = [
                'billing.plans' => $paketHtml,
                'pre_generator' => $preGenHtml,
                'generator' => $genHtml,
                'tools' => $toolsHtml,
            ];
            foreach ($pagesToCheckJs as $pageName => $html) {
                if (preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)</script>#i', (string) $html, $matches)) {
                    foreach ($matches[1] as $idx => $jsCode) {
                        $trimJs = trim($jsCode);
                        if ($trimJs === '' || str_starts_with($trimJs, '{')) {
                            continue; // lewati JSON-LD schema
                        }
                        $tmpJs = sys_get_temp_dir() . "/skripsi_js_audit_{$pageName}_{$idx}.js";
                        file_put_contents($tmpJs, $trimJs);
                        $out = [];
                        $exitCode = 0;
                        exec(escapeshellarg($nodeBin) . ' --check ' . escapeshellarg($tmpJs) . ' 2>&1', $out, $exitCode);
                        @unlink($tmpJs);
                        $this->assertSame(0, $exitCode, "JS syntax error on {$pageName} script #{$idx}:\n" . implode("\n", $out));
                    }
                }
            }
        }

        // 3. Verifikasi ekspor PDF penuh (2-pass Dompdf TOC + penomoran bawah_tengah + diagram non-IT + tabel 3 garis)
        ob_start();
        $pdfRes = $this->actingAs($user)->post(route('project.download.pdf', ['id' => $project->id]), [
            'page_num_position' => 'bawah_tengah',
            'page_num_format' => 'romawi_kecil_arab',
            'line_spacing' => '2.0',
        ]);
        $streamedBytes = (string) ob_get_clean();
        $pdfRes->assertOk();
        $pdfBody = $streamedBytes !== '' ? $streamedBytes : (string) $pdfRes->getContent();
        $this->assertStringStartsWith('%PDF-', $pdfBody);
        $this->assertGreaterThan(2500, strlen($pdfBody));
    }

    public function test_flowchart_parity_multiline_boxes_blue_multicitations_and_english_abstract(): void
    {
        $itTitle = 'Pengembangan Modul Klasifikasi Multikelas Komentar TikTok terhadap Produk Kosmetik Lokal dengan Algoritma Naive Bayes pada Aplikasi Berbasis Web';

        // 1. Koreksi metode default "Kuantitatif (Survei / Regresi)" pada judul algoritma klasifikasi agar Bab I & Bab V bebas halusinasi regresi responden
        $normalizedMethod = GeneratorController::normalizeAccidentalMethodMismatch(
            'Teknik Informatika',
            $itTitle,
            'Kuantitatif (Survei / Regresi)'
        );
        $this->assertStringContainsString('Machine Learning', $normalizedMethod);
        $this->assertTrue(GeneratorController::isEngineeringOrItFlowchartDomain('Pendidikan Teknik Informatika', $itTitle, $normalizedMethod));
        $this->assertFalse(GeneratorController::isEngineeringOrItFlowchartDomain('Pendidikan Agama Islam', 'Strategi Guru PAI dalam Membentuk Akhlak Siswa', 'Kualitatif'));

        // 2. Terjemahan judul ABSTRACT Bahasa Inggris alami & kata kunci multi-kata utuh
        $enTitle = GeneratorController::translateAcademicIndonesianToEnglish($itTitle);
        $this->assertStringContainsString('Development of a Multiclass Classification Module', $enTitle);
        $this->assertStringContainsString('TikTok Comments', $enTitle);
        $this->assertStringContainsString('Local Cosmetic Products', $enTitle);
        $this->assertStringContainsString('Using the Naive Bayes Algorithm', $enTitle);
        $this->assertStringContainsString('Web-Based Application', $enTitle);
        $this->assertStringNotContainsString('Aplikasi', $enTitle);

        $user = User::factory()->create(['plan_code' => 'free']);
        app(BillingService::class)->activatePackageForUser($user, 'starter');
        $user->refresh();
        $project = Project::create([
            'user_id' => $user->id,
            'is_full_unlocked' => true,
            'judul' => $itTitle,
            'prodi' => 'Teknik Informatika',
            'metode_penelitian' => 'Kuantitatif (Survei / Regresi)',
            'bab1_content' => "1.1 Latar Belakang Masalah\nKomentar TikTok dapat diklasifikasikan secara otomatis (Nasution & Sriani, 2026; Yusra & Putri, 2026). Nasution dan Sriani (2026) menegaskan pentingnya normalisasi slang.",
            'bab2_content' => "2.1 Landasan Teori\nTeori Naive Bayes (Manning et al., 2008).\n\nTabel 2.1 Sintesis Penelitian Terdahulu\n| No | Peneliti & Tahun | Judul |\n|---|---|---|\n| 1 | Putra & Sari, 2025 | Klasifikasi Kosmetik |\n\nGambar 2.1 Bagan Kerangka Pemikiran\n```\n[Permasalahan Empiris: Volume komentar TikTok produk kosmetik lokal\nyang besar dan tidak dapat dipantau secara manual]\n↓\n[Landasan Teoretis: Pra-pemrosesan teks bahasa gaul,\npembobotan TF-IDF, dan teorema Multinomial Naive Bayes]\n↓\n[Pengembangan Modul: Implementasi pipeline klasifikasi empat kelas\npada aplikasi berbasis web]\n↓\n[Evaluasi Kinerja: Pengujian Confusion Matrix (akurasi, presisi, recall,\nF1-score) serta pengujian Black-Box]\n↓\n[Luaran Penelitian: Modul klasifikasi komentar TikTok yang akurat\ndan siap digunakan pelaku usaha kosmetik lokal]\n```",
            'citation_validation' => json_encode(['sitasi' => ['gaya' => 'APA 7th', 'tahun_min' => '2023', 'asal' => 'Indonesia']], JSON_UNESCAPED_UNICODE),
            'bab3_content' => "3.1 Desain Penelitian dan Alur Sistem\nSistem ini menguji hipotesis yang telah dirumuskan pada Bab II.\n\nGambar 3.1 Flowchart Alur Kerja Sistem Klasifikasi\n```\n[Mulai]\n↓\n[Input Data Komentar TikTok pada Antarmuka Web]\n↓\n[Format dan Isi Data Komentar Valid?]\n↓\n[Pra-Pemrosesan Teks Otomatis (Case Folding, Cleaning, Stemming)]\n↓\n[Pembobotan Fitur TF-IDF dan Klasifikasi Naive Bayes]\n↓\n[Output Label Kelas Opini dan Visualisasi Web]\n↓\n[Selesai]\n```",
            'bab4_content' => "4.1 Hasil Pengujian\nDataset final melibatkan 1.200 komentar TikTok. Model Multinomial Naive Bayes mencapai akurasi keseluruhan sebesar 86,25% pada data uji.",
            'bab5_content' => "5.1 Kesimpulan\n1. Model mencapai akurasi 86,25%.",
        ]);

        $ctrl = app(GeneratorController::class);

        // 3. Verifikasi kata kunci multi-kata di buildDynamicAbstrakData
        $refAbstrak = new \ReflectionMethod($ctrl, 'buildDynamicAbstrakData');
        $refAbstrak->setAccessible(true);
        $absData = $refAbstrak->invoke($ctrl, $project);
        $this->assertStringContainsString('Klasifikasi Multikelas', $absData['id_keywords']);
        $this->assertStringContainsString('Komentar TikTok', $absData['id_keywords']);
        $this->assertStringContainsString('Multiclass Classification', $absData['en_keywords']);

        // 4. Verifikasi Gambar 2.1 (10 baris terbungkus -> tetap 5 kotak utuh!) & Gambar 3.1 (menyebut "Bab II" di narasi Bab III -> tetap isFramework = false!)
        $refExtractNodes = new \ReflectionMethod($ctrl, 'extractCleanFlowchartNodes');
        $refExtractNodes->setAccessible(true);
        $refDetectFw = new \ReflectionMethod($ctrl, 'detectIsFrameworkDiagram');
        $refDetectFw->setAccessible(true);

        preg_match('/```\n([\s\S]*?)\n```/', (string) $project->bab2_content, $mB2Code);
        $b2Nodes = $refExtractNodes->invoke($ctrl, $mB2Code[1]);
        $this->assertCount(5, $b2Nodes);
        $this->assertTrue($refDetectFw->invoke($ctrl, (string) $project->bab2_content, $mB2Code[1], 'Gambar 2.1 Bagan Kerangka Pemikiran', $b2Nodes));

        preg_match('/```\n([\s\S]*?)\n```/', (string) $project->bab3_content, $mB3Code);
        $b3Nodes = $refExtractNodes->invoke($ctrl, $mB3Code[1]);
        $this->assertCount(7, $b3Nodes);
        $this->assertFalse($refDetectFw->invoke($ctrl, (string) $project->bab3_content, $mB3Code[1], 'Gambar 3.1 Diagram Alur (Flowchart) Prosedur Penelitian', $b3Nodes));

        // 5. Verifikasi ketebalan garis miring jajar genjang & belah ketupat pada PNG Word (.docx)
        $refPng = new \ReflectionMethod($ctrl, 'buildFlowchartWordPng');
        $refPng->setAccessible(true);
        $pngInfo = $refPng->invoke($ctrl, $b3Nodes, false, true);
        $this->assertIsArray($pngInfo);
        $this->assertFileExists($pngInfo['path']);
        $im = imagecreatefrompng($pngInfo['path']);
        $this->assertNotFalse($im);
        $this->assertSame(1400, imagesx($im));
        // Scan baris tengah jajar genjang (sekitar y ~ 160..240 px pada output 2.5x) di sisi kiri miring: pastikan terdapat minimal 3 piksel gelap berurutan (bukan garis tipis 1px pudar!)
        $maxConsecutiveDark = 0;
        for ($scanY = 140; $scanY <= 230; $scanY += 5) {
            $curDark = 0;
            for ($scanX = 180; $scanX <= 360; $scanX++) {
                $rgb = imagecolorat($im, $scanX, $scanY);
                $r = ($rgb >> 16) & 0xFF;
                if ($r < 110) {
                    $curDark++;
                    $maxConsecutiveDark = max($maxConsecutiveDark, $curDark);
                } else {
                    $curDark = 0;
                }
            }
        }
        imagedestroy($im);
        @unlink($pngInfo['path']);
        $this->assertGreaterThanOrEqual(3, $maxConsecutiveDark, 'Garis miring jajar genjang PNG Word harus tebal & hitam pekat (>= 3px pada skala 2.5x).');

        // 6. Verifikasi ekstraksi & deduplikasi sitasi ('dan' vs '&' + kolom Tabel 2.1)
        $refCit = new \ReflectionMethod($ctrl, 'extractInTextCitations');
        $refCit->setAccessible(true);
        $cits = $refCit->invoke($ctrl, $project->bab1_content . "\n" . $project->bab2_content);
        $this->assertContains('Nasution & Sriani (2026)', $cits);
        $this->assertNotContains('Nasution dan Sriani (2026)', $cits);
        $this->assertContains('Yusra & Putri (2026)', $cits);
        $this->assertContains('Putra & Sari (2025)', $cits);

        // 7. Verifikasi JS Workspace nyata via Node: multi-sitasi ';' berwarna biru & Bab III yang menyebut "Bab II" tetap merender kapsul [Mulai] + jajar genjang
        $nodeBin = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($nodeBin !== '') {
            $genHtml = $this->actingAs($user)->get(route('app.index', ['id' => $project->id]))->assertOk()->getContent();
            if (preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)</script>#i', (string) $genHtml, $scripts)) {
                $mainScript = '';
                foreach ($scripts[1] as $sc) {
                    if (str_contains($sc, 'function formatInlineMarkdown') && str_contains($sc, 'function markdownToAcademicHtml')) {
                        $mainScript = $sc;
                        break;
                    }
                }
                $this->assertNotSame('', $mainScript);
                $overlongJsSample = "Gambar 3.1 Flowchart Alur Kerja Sistem pada {$itTitle}\n```\n[Mulai]\n↓\n[Input Data CSV]\n↓\n[Format Valid?]\n↓\n[Output Klasifikasi]\n↓\n[Selesai]\n```";
                $harness = "const mockEl = () => ({ style:{}, dataset:{}, classList:{add:()=>{},remove:()=>{},toggle:()=>{},contains:()=>false}, appendChild:()=>{}, remove:()=>{}, scrollTo:()=>{}, focus:()=>{}, blur:()=>{}, click:()=>{}, getAttribute:()=>'test', setAttribute:()=>{}, addEventListener:()=>{}, querySelector:()=>null, querySelectorAll:()=>[], getBoundingClientRect:()=>({height:0,width:0}), value:'', textContent:'', innerHTML:'', checked:false });\n"
                    . "const window = { addEventListener:()=>{}, location:{href:''}, scrollTo:()=>{} };\n"
                    . "const document = { getElementById:()=>mockEl(), querySelector:()=>mockEl(), querySelectorAll:()=>[], addEventListener:()=>{}, createElement:()=>mockEl(), body:mockEl() };\n"
                    . "const localStorage = { getItem:()=>null, setItem:()=>{}, removeItem:()=>{} };\n"
                    . "const navigator = { clipboard:{} };\n"
                    . "const IntersectionObserver = function(){ return {observe:()=>{},disconnect:()=>{}}; };\n"
                    . "function fetch(){ return Promise.resolve({ok:true,json:()=>Promise.resolve({})}); }\n"
                    . $mainScript . "\n"
                    . "const citHtml = formatInlineMarkdown('Menurut Nasution dan Sriani (2026), penelitian (Nasution & Sriani, 2026; Yusra & Putri, 2026) valid.');\n"
                    . "const bab3Html = markdownToAcademicHtml(" . json_encode((string) $project->bab3_content) . ");\n"
                    . "const bab2Html = markdownToAcademicHtml(" . json_encode((string) $project->bab2_content) . ");\n"
                    . "const overlongHtml = markdownToAcademicHtml(" . json_encode($overlongJsSample) . ");\n"
                    . "chapterContents.bab3 = " . json_encode($overlongJsSample) . ";\n"
                    . "const dgList = extractFiguresForDocument({ bab1:{startPage:1,endPage:6,pageCount:6}, bab2:{startPage:7,endPage:18,pageCount:12}, bab3:{startPage:19,endPage:30,pageCount:12}, bab4:{startPage:31,endPage:45,pageCount:15}, bab5:{startPage:46,endPage:49,pageCount:4} });\n"
                    . "console.log(JSON.stringify({ citHtml, bab3HasPolygon: bab3Html.includes('<polygon'), bab3HasCapsule: /rx=\"1[4-9]|2[0-9]\"/.test(bab3Html), bab2RectCount: (bab2Html.match(/<rect /g) || []).length, bab2HasEllipsis: bab2Html.includes('...'), overlongCapCount: (overlongHtml.match(/Gambar 3\.1 Flowchart Alur Kerja Sistem/g) || []).length, overlongHasLong: overlongHtml.includes('pada Pengembangan'), dgTitles: dgList.map(x => x.title) }));\n"
                    . "process.exit(0);\n";

                $tmpHarness = sys_get_temp_dir() . '/skripsi_preview_harness_' . uniqid() . '.js';
                file_put_contents($tmpHarness, $harness);
                $outLines = [];
                $code = 0;
                exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($tmpHarness) . ' 2>&1', $outLines, $code);
                @unlink($tmpHarness);
                $this->assertSame(0, $code, "Node harness failed:\n" . implode("\n", $outLines));
                $jsonLine = end($outLines) ?: '{}';
                $resObj = json_decode($jsonLine, true);
                $this->assertIsArray($resObj);
                $this->assertStringContainsString('data-author="Nasution dan Sriani"', $resObj['citHtml']);
                $this->assertStringNotContainsString('data-author="Menurut ', $resObj['citHtml']);
                $this->assertStringContainsString('data-author="Nasution &amp; Sriani"', $resObj['citHtml']);
                $this->assertStringContainsString('data-author="Yusra &amp; Putri"', $resObj['citHtml']);
                $this->assertGreaterThanOrEqual(3, substr_count($resObj['citHtml'], 'academic-cite-badge cite-blue'));
                $this->assertTrue($resObj['bab3HasPolygon'], 'Web Preview Gambar 3.1 Flowchart Sistem harus merender jajar genjang/belah ketupat (<polygon>)!');
                $this->assertTrue($resObj['bab3HasCapsule'], 'Web Preview Gambar 3.1 Flowchart Sistem harus merender kapsul oval MULAI/SELESAI!');
                $this->assertSame(6, $resObj['bab2RectCount']);
                $this->assertFalse($resObj['bab2HasEllipsis'], 'Bagan Kerangka Pemikiran Gambar 2.1 DILARANG memotong teks dengan elipsis (...)!');
                $this->assertSame(1, $resObj['overlongCapCount'], 'Web Preview harus menampilkan tepat 1 caption ringkas di bawah Gambar 3.1!');
                $this->assertFalse($resObj['overlongHasLong'], 'Web Preview tidak boleh membocorkan judul skripsi panjang pada caption Gambar 3.1!');
                $this->assertContains('Gambar 3.1 Flowchart Alur Kerja Sistem', $resObj['dgTitles']);
                $this->assertNotContains('Gambar 3.1 Diagram Alur (Flowchart) Prosedur Penelitian', $resObj['dgTitles']);
            }
        }

        // 8. Verifikasi kepatuhan pengaturan sitasi form proyek (Asal: Indonesia & Tahun >= 2023) + Tabel PDF Full-Grid
        $refMaster = new \ReflectionMethod($ctrl, 'promptMaster');
        $refMaster->setAccessible(true);
        $masterOut = $refMaster->invoke($ctrl, $project);
        $this->assertStringContainsString('INDONESIA SAJA', $masterOut);
        $this->assertStringNotContainsString('Manning, Raghavan', $masterOut);

        $refPdfFmt = new \ReflectionMethod($ctrl, 'formatAcademicContentForPdf');
        $refPdfFmt->setAccessible(true);
        $pdfTblHtml = $refPdfFmt->invoke($ctrl, (string) $project->bab2_content, $itTitle);
        $this->assertStringContainsString('border:0.75pt solid #000000', $pdfTblHtml);
        $this->assertStringContainsString('border:0.65pt solid #000000', $pdfTblHtml);

        // 9. Verifikasi regresi:
        //    - Caption Gambar 3.1 sepanjang 190 karakter diringkas menjadi "Gambar 3.1 Flowchart Alur Kerja Sistem",
        //      muncul HANYA SATU KALI di bawah diagram, dan TIDAK PERNAH jatuh ke hardcode "Bagan Alur Prosedur Penelitian"!
        //    - Nomor Tabel 3.3 yang duplikat di Bab III otomatis diurutkan ulang menjadi Tabel 3.3, Tabel 3.4, Tabel 3.5!
        //    - Akronim "AI Universitas" tetap kapital ("AI", bukan "Ai") & ABSTRACT Inggris menulis "3,000 comments"!
        $overlongBab3 = "3.1 Desain Penelitian dan Flowchart Alur Kerja Sistem\n\n"
            . "Gambar 3.1 Flowchart Alur Kerja Sistem pada {$itTitle}\n"
            . "```\n[Mulai]\n↓\n[Input Data Teks / Unggah Berkas CSV pada Antarmuka Sistem]\n↓\n[Format Berkas dan Data Masukan Valid?]\n↓\n[Pra-Pemrosesan Teks Otomatis]\n↓\n[Output Label Kategori Kelas pada Aplikasi Web]\n↓\n[Selesai]\n```\n\n"
            . "Tabel 3.1 Skema Kategori Kelas\n| Kelas | Kriteria |\n|---|---|\n| Pujian | Apresiasi positif |\n\n"
            . "Tabel 3.2 Spesifikasi Pra-Pemrosesan\n| Tahap | Aturan |\n|---|---|\n| Case Folding | Huruf kecil |\n\n"
            . "Tabel 3.3 Pembagian Data\n| Kelas | Jumlah |\n|---|---|\n| Pujian | 800 |\n\n"
            . "Struktur matriks evaluasi disajikan pada Tabel 3.3.\n\n"
            . "Tabel 3.3 Struktur Matriks Confusion Matrix\n| Aktual | Prediksi |\n|---|---|\n| TP | FP |\n\n"
            . "Skenario pengujian disajikan pada Tabel 3.4.\n\n"
            . "Tabel 3.4 Rancangan Pengujian Black-Box\n| Fitur | Hasil |\n|---|---|\n| Unggah CSV | Valid |\n";

        $project->update([
            'bab3_content' => $overlongBab3,
            'bab4_content' => 'Dataset bersih yang digunakan dalam penelitian ini berjumlah 3.000 komentar. Evaluasi mencapai akurasi keseluruhan sebesar 87,33 persen.',
        ]);
        $project->refresh();

        $refExtractFigs = new \ReflectionMethod($ctrl, 'extractFiguresForProject');
        $refExtractFigs->setAccessible(true);
        $figList = $refExtractFigs->invoke($ctrl, $project, false);
        $figLabels = array_column($figList, 'label');
        $this->assertContains('Gambar 3.1 Flowchart Alur Kerja Sistem', $figLabels);
        foreach ($figLabels as $fl) {
            $this->assertStringNotContainsString('Prosedur Penelitian', $fl);
            $this->assertLessThanOrEqual(65, mb_strlen($fl));
        }

        $refExtractTbls = new \ReflectionMethod($ctrl, 'extractTablesForProject');
        $refExtractTbls->setAccessible(true);
        $tblList = $refExtractTbls->invoke($ctrl, $project, false);
        $tblLabels = array_column($tblList, 'label');
        $this->assertContains('Tabel 3.3 Pembagian Data', $tblLabels);
        $this->assertContains('Tabel 3.4 Struktur Matriks Confusion Matrix', $tblLabels);
        $this->assertContains('Tabel 3.5 Rancangan Pengujian Black-Box', $tblLabels);

        $pdfBab3Html = $refPdfFmt->invoke($ctrl, $overlongBab3, $itTitle);
        $this->assertSame(1, substr_count($pdfBab3Html, 'Gambar 3.1 Flowchart Alur Kerja Sistem'));
        $this->assertStringNotContainsString('Bagan Alur Prosedur Penelitian', $pdfBab3Html);
        $this->assertStringNotContainsString('Flowchart Alur Kerja Sistem pada Pengembangan', $pdfBab3Html);
        $this->assertStringContainsString('disajikan pada Tabel 3.4.', $pdfBab3Html);
        $this->assertStringContainsString('Tabel 3.4 Struktur Matriks Confusion Matrix', $pdfBab3Html);
        $this->assertStringContainsString('Tabel 3.5 Rancangan Pengujian Black-Box', $pdfBab3Html);

        $refSentCase = new \ReflectionMethod($ctrl, 'formatAcademicSentenceCaseLabel');
        $refSentCase->setAccessible(true);
        $this->assertSame('AI Universitas', $refSentCase->invoke($ctrl, 'AI UNIVERSITAS'));

        $refAbs = new \ReflectionMethod($ctrl, 'buildDynamicAbstrakData');
        $refAbs->setAccessible(true);
        $absData = $refAbs->invoke($ctrl, $project);
        $this->assertStringContainsString('involving 3,000 comments', $absData['en_body']);
        $this->assertStringNotContainsString('involving 3.000 comments', $absData['en_body']);

        // 10. Verifikasi nyata ekspor Word (.docx) OOXML:
        //     - Caption Gambar 3.1 hanya muncul di DAFTAR GAMBAR + 1x di bawah gambar (0x di atas gambar, 0x "Bagan Alur Prosedur Penelitian")
        //     - Tabel 3.3, 3.4, 3.5 semuanya unik & tercantum di DAFTAR TABEL + isi Bab III
        //     - "AI Universitas" & "involving 3,000 comments" ter-render benar di Word
        $metaCur = json_decode((string) $project->citation_validation, true) ?: [];
        $metaCur['kampus'] = 'AI UNIVERSITAS';
        $project->update(['citation_validation' => json_encode($metaCur)]);
        $project->refresh();

        $dlWord = $this->actingAs($user)->post(route('app.downloadDocx', ['id' => $project->id]), [
            'page_num_position' => 'bawah_tengah',
            'page_num_format' => 'romawi_kecil_arab',
            'line_spacing' => '2.0',
        ]);
        $dlWord->assertOk();
        $wordFile = $dlWord->getFile()->getPathname();
        $zipWord = new ZipArchive();
        $this->assertTrue($zipWord->open($wordFile) === true);
        $wordXml = (string) $zipWord->getFromName('word/document.xml');
        $zipWord->close();

        $this->assertStringNotContainsString('Bagan Alur Prosedur Penelitian', $wordXml);
        $this->assertStringNotContainsString('Flowchart Alur Kerja Sistem pada Pengembangan', $wordXml);
        $this->assertSame(2, substr_count($wordXml, 'Gambar 3.1 Flowchart Alur Kerja Sistem'), 'Word XML harus memuat Gambar 3.1 tepat 2x (1x di DAFTAR GAMBAR + 1x di bawah diagram Bab III)!');
        $this->assertStringContainsString('Tabel 3.4 Struktur Matriks Confusion Matrix', $wordXml);
        $this->assertStringContainsString('Tabel 3.5 Rancangan Pengujian Black-Box', $wordXml);
        $this->assertStringContainsString('AI Universitas', $wordXml);
        $this->assertStringNotContainsString('Ai Universitas', $wordXml);
        $this->assertStringContainsString('involving 3,000 comments', $wordXml);

        // 11. Verifikasi audit IoT Tambak Rumput Laut (Standar Dosen Pembimbing):
        //     - Judul kapital menjaga notasi ilmiah "pH" (bukan "PH")
        //     - Terjemahan judul Inggris & Keywords multi-kata bebas bahasa gado-gado ("Seaweed Pond Water Quality", "Temperature, pH, and Salinity Sensors")
        //     - ABSTRAK mengabaikan kalimat definisi rumus SUS = ((R1 - 1)... dan memilih temuan empiris nyata
        //     - DAFTAR TABEL mengabaikan kalimat paragraf "Tabel 4.3 menyajikan..." dan menangkap caption asli di bawahnya
        //     - Flowchart Gambar 3.1 menghapus kotak kontradiktif "Penandaan Data Tidak Valid" pada jalur "Ya" & memakai jajar genjang pada Pembacaan Sensor / Penyajian Data
        $iotTitle = 'Pengembangan Sistem Monitoring Kualitas Air Tambak Rumput Laut Berbasis Internet of Things dengan Metode Prototyping dan Evaluasi Akurasi Sensor Suhu, pH, serta Salinitas';
        $this->assertStringContainsString('pH', GeneratorController::formatAcademicUppercaseTitle($iotTitle));
        $this->assertStringNotContainsString(' PH,', GeneratorController::formatAcademicUppercaseTitle($iotTitle));

        $enIot = GeneratorController::translateAcademicIndonesianToEnglish($iotTitle);
        $this->assertStringContainsString('Seaweed Pond Water Quality', $enIot);
        $this->assertStringContainsString('Temperature, pH, and Salinity Sensors', $enIot);
        $this->assertStringNotContainsString('Tambak', $enIot);
        $this->assertStringNotContainsString('Salinitas', $enIot);

        $iotBab3 = "3.1 Tahapan Metode Pengembangan Sistem\n\nGambar 3.1 Flowchart Alur Kerja Sistem\n```\n[Mulai]\n↓\n[Inisialisasi Sensor DS18B20, pH Elektroda, dan Konduktivitas]\n↓\n[Pembacaan Data Suhu, pH, dan Salinitas dari Sensor]\n↓\n[Konversi Sinyal Analog ke Digital (ADC) oleh Mikrokontroler]\n↓\n[Validasi Rentang Nilai Pembacaan Sensor Sesuai Spesifikasi?]\n↓\n[Penandaan Data Tidak Valid dan Pengulangan Pembacaan]\n↓\n[Pemformatan Data dalam Struktur JSON]\n↓\n[Penyajian Data Real-Time pada Antarmuka Web]\n↓\n[Pengguna Memantau Nilai Suhu, pH, dan Salinitas]\n↓\n[Selesai]\n```";
        $iotBab4 = "4.3 Hasil Pengujian Sistem\n\nSkor SUS dihitung dengan rumus SUS = ((R1 - 1) + (5 - R2)) × 2,5, dengan R1 hingga R10 adalah skor jawaban responden untuk setiap pernyataan.\n\nTabel 4.3 menyajikan hasil pengujian black-box testing pada seluruh modul sistem monitoring kualitas air tambak rumput laut.\n\nTabel 4.3 Hasil Pengujian Black-Box Testing Sistem Monitoring Kualitas Air Tambak\n| No | Modul/Skenario Uji | Status |\n|---|---|---|\n| 1 | Pembacaan sensor suhu | Valid |\n\nRata-rata skor SUS yang diperoleh dari sepuluh responden mencapai skor SUS sebesar 77,7 yang termasuk dalam kategori baik.";

        $iotProj = Project::create([
            'user_id' => $user->id,
            'judul' => $iotTitle,
            'prodi' => 'informatika',
            'metode_penelitian' => 'R&D / Pengembangan Sistem',
            'bab3_content' => $iotBab3,
            'bab4_content' => $iotBab4,
            'is_full_unlocked' => true,
        ]);

        $iotAbs = $refAbs->invoke($ctrl, $iotProj);
        $this->assertStringNotContainsString('((R1 - 1)', $iotAbs['id_body']);
        $this->assertStringContainsString('77,7', $iotAbs['id_body']);
        $this->assertStringContainsString('Program Studi Informatika', $iotAbs['id_body']);
        $this->assertStringContainsString('Tambak Rumput Laut', $iotAbs['id_keywords']);
        $this->assertStringContainsString('Seaweed Pond', $iotAbs['en_keywords']);

        $iotTables = $refExtractTbls->invoke($ctrl, $iotProj, false);
        $iotTableLabels = array_column($iotTables, 'label');
        $this->assertContains('Tabel 4.3 Hasil Pengujian Black-Box Testing Sistem Monitoring Kualitas Air Tambak', $iotTableLabels);
        foreach ($iotTableLabels as $lbl) {
            $this->assertStringNotContainsString('menyajikan hasil', $lbl);
        }

        $refCleanNodes = new \ReflectionMethod($ctrl, 'extractCleanFlowchartNodes');
        $refCleanNodes->setAccessible(true);
        $iotNodes = $refCleanNodes->invoke($ctrl, $iotBab3);
        $this->assertNotContains('Penandaan Data Tidak Valid dan Pengulangan Pembacaan', $iotNodes);
        $this->assertNotContains('Pengguna Memantau Nilai Suhu, pH, dan Salinitas', $iotNodes);

        // 12. Verifikasi Cari Jurnal (findJournals) tetap mengekstrak kata kunci inti & DOI asli ketika diberi judul skripsi panjang 20 kata,
        //     serta Dosen AI otomatis mengenali konteks proyek aktif mahasiswa!
        \Illuminate\Support\Facades\Http::fake([
            'api.openalex.org/*' => \Illuminate\Support\Facades\Http::response([
                'results' => [
                    [
                        'title' => 'Rancang Bangun Sistem Monitoring Suhu dan Salinitas Air pada Lahan Rumput Laut Berbasis IoT',
                        'publication_year' => 2024,
                        'doi' => 'https://doi.org/10.31850/jmosfet.v3i1.2158',
                        'authorships' => [
                            ['author' => ['display_name' => 'PAWELLOI A. I.']],
                            ['author' => ['display_name' => 'MUKMIN M.']],
                        ],
                        'primary_location' => [
                            'source' => ['display_name' => 'Jurnal Mosfet'],
                            'pdf_url' => 'https://doi.org/10.31850/jmosfet.v3i1.2158',
                        ],
                        'open_access' => ['oa_url' => 'https://doi.org/10.31850/jmosfet.v3i1.2158'],
                        'biblio' => ['volume' => '3', 'issue' => '1', 'first_page' => '5', 'last_page' => '9'],
                    ],
                ],
            ], 200),
            'api.crossref.org/*' => \Illuminate\Support\Facades\Http::response(['message' => ['items' => []]], 200),
        ]);

        $jResp = $this->actingAs($user)->postJson(route('tools.journals'), [
            'keyword' => $iotTitle,
            'scope' => 'id',
        ]);
        $jResp->assertOk()->assertJson(['status' => 'success']);
        $jData = $jResp->json('data');
        $this->assertNotEmpty($jData);
        $this->assertSame('https://doi.org/10.31850/jmosfet.v3i1.2158', $jData[0]['doi_url']);
        $this->assertStringContainsString('Pawelloi', $jData[0]['author']);
        $this->assertStringNotContainsString('PAWELLOI', $jData[0]['author']);
        $this->assertTrue($jData[0]['is_real_oa']);

        $refMentorBrief = new \ReflectionMethod($ctrl, 'buildActiveStudentProjectBriefForMentor');
        $refMentorBrief->setAccessible(true);
        $brief = (string) $refMentorBrief->invoke($ctrl, $iotProj->id);
        $this->assertStringContainsString('Tambak Rumput Laut', $brief);
        $this->assertStringContainsString('R&D / Pengembangan Sistem', $brief);

        // 13. Verifikasi 18 artikel Blog SEO (per jurusan & metodologi), Schema.org FAQPage + ItemList, dan Sitemap XML
        $allArticles = \App\Http\Controllers\BlogController::getArticles();
        $this->assertGreaterThanOrEqual(18, count($allArticles));

        $blogIdxHtml = (string) $this->get('/blog')->assertOk()->getContent();
        $this->assertStringContainsString('"@type":"ItemList"', $blogIdxHtml);
        $this->assertStringContainsString('id="blog-category-tabs"', $blogIdxHtml);
        $this->assertStringContainsString('data-cat="Ide &amp; Judul Skripsi"', $blogIdxHtml);
        $this->assertStringNotContainsString('onclick="filterBlogArticles(', $blogIdxHtml);

        $sitemapXml = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        foreach ($allArticles as $art) {
            $this->assertStringContainsString('/blog/' . $art['slug'], $sitemapXml);
            $artRes = $this->get('/blog/' . $art['slug'])->assertOk();
            if (!empty($art['faqs'])) {
                $this->assertStringContainsString('"@type":"FAQPage"', (string) $artRes->getContent());
            }
        }

        // 14. Verifikasi API Key yang ditambahkan akun Owner/Admin otomatis dapat dipakai akun mahasiswa lain (Starter/Free),
        //     fallback HTTP 402 v4-pro -> flash, pesan gangguan sistem bersih, dan Parafrase 2-Tab (Salin & Proyek Per Bab tanpa .docx)
        $adminOwner = \App\Models\User::firstOrCreate(
            ['email' => 'muhalwisyahrir@gmail.com'],
            ['name' => 'Owner Admin', 'password' => bcrypt('secret123')]
        );
        $starterStudent = \App\Models\User::firstOrCreate(
            ['email' => 'ciyylarr@gmail.com'],
            ['name' => 'ciyylarr', 'password' => bcrypt('secret123'), 'plan_code' => 'starter', 'plan_expires_at' => now()->addMonth()]
        );
        $adminKeyRow = [
            'user_id' => $adminOwner->id,
            'key' => \Illuminate\Support\Facades\Crypt::encryptString('sk-admin-shared-pool-key-999999'),
            'is_active' => true,
            'usage_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('api_keys', 'provider')) {
            $adminKeyRow['provider'] = 'deepseek';
        }
        \Illuminate\Support\Facades\DB::table('api_keys')->insert($adminKeyRow);

        $simulateTotalOutage = false;
        $seenAuthHeaders = [];
        \Illuminate\Support\Facades\Http::fake([
            'api.deepseek.com/*' => function (\Illuminate\Http\Client\Request $req) use (&$simulateTotalOutage, &$seenAuthHeaders) {
                $authHeader = $req->header('Authorization')[0] ?? '';
                $seenAuthHeaders[] = $authHeader;
                $modelName = $req->data()['model'] ?? '';
                if ($simulateTotalOutage || $modelName === 'deepseek-v4-pro') {
                    return \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Insufficient Balance']], 402);
                }
                return \Illuminate\Support\Facades\Http::response([
                    'choices' => [['message' => ['content' => 'Kalimat ilmiah hasil parafrase untuk mahasiswa Starter [[SITASI_1]]' . "\n\n" . '[[STRUKTUR_BLOK_1]]' . "\n\n" . '[[STRUKTUR_BLOK_2]]'], 'finish_reason' => 'stop']],
                ], 200);
            },
            '*' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Unavailable']], 503),
        ]);

        // Mahasiswa ciyylarr@gmail.com memanggil tools.paraphrase per bab berisi flowchart & tabel -> harus memakai key Admin & struktur utuh
        $chapterWithDiagram = "3.1 Prosedur Penelitian\nAlur sistem mengacu pada Abdurohim et al. (2024) dengan p < 0.05.\n\n```flowchart\nMulai -> Input Data -> Selesai\n```\n\nTabel 3.1 Jadwal Penelitian\n| Kegiatan | Bulan 1 |\n| --- | --- |\n| Observasi | v |";
        $paraRes = $this->actingAs($starterStudent)->postJson(route('tools.paraphrase'), [
            'text' => $chapterWithDiagram,
            'style' => 'natural',
            'intensity' => 'sedang',
        ])->assertOk();
        $this->assertContains('Bearer sk-admin-shared-pool-key-999999', $seenAuthHeaders);
        $paraResultText = (string) $paraRes->json('result');
        $this->assertStringContainsString('Abdurohim et al. (2024)', $paraResultText);
        $this->assertStringContainsString("```flowchart\nMulai -> Input Data -> Selesai\n```", $paraResultText);
        $this->assertStringContainsString("| Kegiatan | Bulan 1 |", $paraResultText);

        // Jika seluruh model/key 402 (kredit habis total), pesan wajib bersih tanpa menyebut DeepSeek/Gemini/402
        $simulateTotalOutage = true;
        $aiMgr = app(\App\Services\AIManagerService::class);
        $caughtMsg = '';
        try {
            $aiMgr->generateText('Uji credit habis total.');
        } catch (\Exception $ex) {
            $caughtMsg = $ex->getMessage();
        }
        $this->assertSame(\App\Services\AIManagerService::SYSTEM_DISRUPTION_MESSAGE, $caughtMsg);
        $this->assertStringNotContainsStringIgnoringCase('DeepSeek', $caughtMsg);
        $this->assertStringNotContainsStringIgnoringCase('Gemini', $caughtMsg);
        $this->assertStringNotContainsStringIgnoringCase('402', $caughtMsg);

        $appHtml = (string) $this->actingAs($starterStudent)->get(route('app.create'))->assertOk()->getContent();
        $this->assertStringContainsString('id="sl-system-notice-modal"', $appHtml);
        $this->assertStringContainsString('Hubungi Pengembang', $appHtml);
        $this->assertStringContainsString('Kalimat per Kalimat', $appHtml);
        $this->assertStringContainsString('Per bab, langsung dari proyekmu', $appHtml);
        $this->assertStringNotContainsString('id="para-file-input"', $appHtml);

        // 15. Verifikasi Panel Admin 4-Tab + Sisa Kuota Semua 7 Fitur AI
        $this->post(route('admin.login'), ['pin' => 'admin123'])->assertRedirect(route('admin.dashboard'));
        $adminHtml = (string) $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('id="admin-tab-users"', $adminHtml);
        $this->assertStringContainsString('id="admin-tab-projects"', $adminHtml);
        $this->assertStringContainsString('id="admin-tab-transactions"', $adminHtml);
        $this->assertStringContainsString('id="admin-tab-withdrawals"', $adminHtml);
        $this->assertStringContainsString('Detail 6 Fitur AI', $adminHtml);
        $this->assertStringNotContainsString('id="pane-plagiarism"', $appHtml);
        $this->assertStringNotContainsString('id="para-send-plag-btn"', $appHtml);
        $this->assertStringContainsString('id="admin-quota-modal"', $adminHtml);

        // 16. Verifikasi Parafrase tahan terhadap karakter UTF-8 ber-byte 0x85 (Å, ⁵, …, •, μg/mL) yang sebelumnya terbelah oleh preg_split tanpa /u
        $simulateTotalOutage = false;
        $utf8TrapInput = "Ekstrak etanol 75% daun legundi (Vitex trifolia L.) pada suhu 40°C dengan panjang gelombang 415 Å dan konsentrasi 12,4 μg/mL — hasil uji stabil (Abdurohim et al., 2024).";
        $utf8Res = $this->actingAs($adminOwner)->postJson(route('tools.paraphrase'), [
            'text' => $utf8TrapInput,
            'style' => 'natural',
            'intensity' => 'sedang',
        ])->assertOk();
        $this->assertSame('success', $utf8Res->json('status'));
        $this->assertStringContainsString('Abdurohim et al., 2024', (string) $utf8Res->json('result'));

        // 17. Verifikasi Admin bisa mengganti paket user dari UNLIMITED_3M ke Paket Hemat (forceReplace = true)
        $unlimitedUser = \App\Models\User::factory()->create([
            'name' => 'Rahmat Wamloly',
            'email' => 'wamlolyr@gmail.com',
            'plan_code' => 'unlimited_3m',
            'plan_expires_at' => now()->addMonths(5),
        ]);
        // Proyek Bab 1-5 milik user Unlimited dengan is_full_unlocked = false wajib tetap tampil di Contoh Hasil publik
        $unlimProj = \App\Models\Project::create([
            'user_id' => $unlimitedUser->id,
            'judul' => 'Analisis Sistem Rekomendasi Tanaman Pangan Berbasis Machine Learning di Maluku',
            'prodi' => 'Teknik Informatika',
            'metodologi' => 'R&D / Pengembangan Sistem',
            'is_full_unlocked' => false,
            'bab1_content' => str_repeat('Latar belakang penelitian sistem rekomendasi tanaman pangan di wilayah Maluku. ', 6),
            'bab2_content' => str_repeat('Tinjauan pustaka algoritma machine learning dan kajian penelitian terdahulu. ', 6),
            'bab3_content' => str_repeat('Metodologi pengembangan sistem prototyping dan pengujian akurasi model. ', 6),
            'bab4_content' => str_repeat('Hasil evaluasi akurasi klasifikasi dan pembahasan temuan eksperimen. ', 6),
            'bab5_content' => str_repeat('Kesimpulan penelitian serta saran pengembangan sistem rekomendasi selanjutnya. ', 6),
            'daftar_pustaka' => 'Abdurohim et al. (2024). Machine Learning in Agriculture. Jurnal Informatika.',
        ]);
        $landingHtml = (string) $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('Analisis Sistem Rekomendasi Tanaman Pangan', $landingHtml);

        $this->post(route('admin.users.plan', ['id' => $unlimitedUser->id]), [
            'plan_code' => 'hemat',
            'is_free_grant' => '1',
        ])->assertRedirect();
        $unlimitedUser->refresh();
        $this->assertSame('hemat', $unlimitedUser->plan_code);
        $this->assertGreaterThanOrEqual(3, (int) $unlimitedUser->project_quota_limit);

        // 18. Verifikasi tabel 4 kolom dengan baris ringkasan "Jumlah sampel akhir" di kolom "No" otomatis digeser ke kolom 1 & lebar proporsional
        $normTblRef = new \ReflectionMethod($ctrl, 'normalizeAcademicTableRowsForExport');
        $normTblRef->setAccessible(true);
        $pctTblRef = new \ReflectionMethod($ctrl, 'computeSmartAcademicColumnPercentages');
        $pctTblRef->setAccessible(true);
        $sampleTblRows = [
            ['No', 'Kriteria Inklusi', 'Terpenuhi', 'Tidak Terpenuhi'],
            ['1', 'LKPD Kabupaten Buru telah diaudit BPK RI', '4', ''],
            ['2', 'Data PAD, DAU, dan Belanja Modal tersedia rinci', '4', ''],
            ['Jumlah sampel akhir', '', '4', ''],
        ];
        $normRows = $normTblRef->invoke($ctrl, $sampleTblRows, true);
        $this->assertSame('', $normRows[3][0]);
        $this->assertSame('Jumlah sampel akhir', $normRows[3][1]);
        $smart4Col = $pctTblRef->invoke($ctrl, $normRows, 4, true);
        $this->assertSame('6%', $smart4Col[0]);
        $this->assertGreaterThan(35.0, (float) rtrim($smart4Col[1], '%'));
    }
}
