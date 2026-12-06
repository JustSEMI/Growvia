@extends('layouts.petani')
@section('title', 'Edukasi Cabai Rawit SNI - Growvia')
@section('page', 'Edukasi')

@section('content')
<x-page-header
    title="Panduan Cabai Rawit."
    description="Standar lingkungan tumbuh dan mutu panen Capsicum frutescens sesuai SNI 4480:2016 serta praktik hortikultura yang baik."
    live="SNI 4480:2016"
>
    <x-slot:eyebrow>Panel petani / Edukasi</x-slot:eyebrow>
</x-page-header>

@php
    $quickSpecs = [
        [
            'label' => 'Suhu Udara',
            'value' => '25–30 °C',
            'note' => 'Malam 18–22 °C · Device 1',
            'icon' => 'thermometer',
            'tone' => 'amber',
        ],
        [
            'label' => 'Lembap Udara',
            'value' => '60–80 %',
            'note' => 'Ideal 60–70 % · Device 1',
            'icon' => 'drop',
            'tone' => 'blue',
        ],
        [
            'label' => 'Media & Tanah',
            'value' => '60–80 %',
            'note' => 'pH 6,0–6,8 · Device 2',
            'icon' => 'leaf',
            'tone' => 'green',
        ],
        [
            'label' => 'Mutu SNI',
            'value' => 'Super · 1 · 2',
            'note' => 'SNI 4480:2016 · ≤ 4 cm',
            'icon' => 'shield',
            'tone' => 'green',
        ],
    ];

    $topics = [
        [
            'code' => '01',
            'category' => 'climate',
            'title' => 'Suhu Udara & Ventilasi',
            'subtitle' => 'Kipas & pengendalian stres panas di greenhouse',
            'badge' => '25–30 °C',
            'tone' => 'amber',
            'icon' => 'thermometer',
            'open' => true,
            'summary' => 'Cabai rawit (Capsicum frutescens L.) beradaptasi pada rentang 21–34 °C, namun dalam greenhouse suhu siang perlu dijaga di 25–30 °C agar bunga dan bakal buah tidak rontok akibat stres panas.',
            'specs' => [
                ['Suhu siang ideal', '25–30 °C'],
                ['Suhu malam ideal', '18–22 °C'],
                ['Batas waspada', '> 30 °C (aktifkan kipas/naungan)'],
            ],
            'actions' => [
                'Setel batas atas kipas (th_suhu_max) di Pengaturan mendekati 30 °C sesuai fase tanaman.',
                'Saat Device 1 melampaui ambang, pastikan kipas menyala serta ventilasi sisi greenhouse terbuka.',
                'Periksa dua sensor suhu (Suhu 1 & Suhu 2) untuk memastikan aliran udara merata di area tajuk.',
            ],
        ],
        [
            'code' => '02',
            'category' => 'climate',
            'title' => 'Kelembapan Udara & OPT',
            'subtitle' => 'Cegah antraknosa, jamur daun, dan kutu kebul',
            'badge' => '60–80 % RH',
            'tone' => 'blue',
            'icon' => 'drop',
            'open' => false,
            'summary' => 'Kelembapan relatif (RH) mengatur laju transpirasi cabai rawit. Angka di atas 80% mempercepat penyakit jamur seperti antraknosa (patek), sedangkan di bawah 60% memicu stres air dan serangan hama.',
            'specs' => [
                ['Kelembapan optimal', '60–70 % RH'],
                ['Batas toleransi', '60–80 % RH'],
                ['Risiko > 80 % RH', 'Jamur/antraknosa & serapan Ca turun'],
            ],
            'actions' => [
                'Jika RH terus di atas 80%, nyalakan kipas sirkulasi dan kurangi penyiraman sore agar uap tidak mengembun.',
                'Atur jarak tanam dan pangkas tunas air berlebih supaya sirkulasi udara di sela daun tetap lancar.',
                'Pantau gejala hama tungau dan kutu kebul apabila RH turun di bawah 60% dalam waktu lama.',
            ],
        ],
        [
            'code' => '03',
            'category' => 'climate',
            'title' => 'Kelembapan Media, pH & Irigasi',
            'subtitle' => 'Kapasitas lapang, komposisi media, dan drainase akar',
            'badge' => 'pH 6,0–6,8',
            'tone' => 'green',
            'icon' => 'leaf',
            'open' => false,
            'summary' => 'Akar cabai rawit membutuhkan media gembur dan lembap stabil pada 60–80% kapasitas lapang tanpa genangan. Media terlalu basah (waterlogging) cepat memicu busuk akar.',
            'specs' => [
                ['Lembap tanah ideal', '60–80 % kapasitas lapang'],
                ['pH media optimal', '6,0–6,8 (toleran 5,5–7,0)'],
                ['Media pot/polybag', 'Tanah : Kompos : Sekam bakar (2:1:1)'],
            ],
            'actions' => [
                'Bila tanah masam (pH < 6,0), tambahkan kapur pertanian/dolomit 2–4 minggu sebelum pindah tanam.',
                'Tancapkan probe Tanah 1–3 di zona perakaran aktif dan kalibrasi batas soil_on serta soil_off dengan media setempat.',
                'Gunakan irigasi terukur pagi atau sore hari; pastikan lubang drainase polybag atau bedengan mengalir lancar.',
            ],
        ],
        [
            'code' => '04',
            'category' => 'climate',
            'title' => 'Cahaya Penuh & Tandon Pompa',
            'subtitle' => 'Kebutuhan sinar matahari dan keandalan air irigasi',
            'badge' => 'Tandon >= 20 %',
            'tone' => 'blue',
            'icon' => 'tank',
            'open' => false,
            'summary' => 'Cabai rawit menghendaki pencahayaan penuh sepanjang hari pada ketinggian 0–1.000 mdpl. Naungan berlebih menurunkan pembungaan, sementara tandon harus terjaga untuk menyuplai irigasi tetes.',
            'specs' => [
                ['Kebutuhan cahaya', 'Sinar matahari penuh (tanpa naungan berat)'],
                ['Adaptasi lahan', '0–1.000 mdpl'],
                ['Pengaman tandon', 'Jaga di atas tank_min (>= 20 %)'],
            ],
            'actions' => [
                'Bersihkan plastik UV atau atap greenhouse secara berkala agar transmisi cahaya tidak terhambat debu.',
                'Periksa level air Tandon Device 2 serta kebersihan saringan dan selang tetes sebelum mengaktifkan mode otomatis.',
                'Atur durasi maksimum pompa (pump_max_run) untuk mencegah over-watering saat sensor atau selang terganggu.',
            ],
        ],
        [
            'code' => '05',
            'category' => 'sni',
            'title' => 'Kelas Mutu & Ukuran SNI 4480:2016',
            'subtitle' => 'Standar BSN mutu buah segar Capsicum frutescens L.',
            'badge' => 'SNI 4480:2016',
            'tone' => 'green',
            'icon' => 'shield',
            'open' => false,
            'summary' => 'SNI 4480:2016 (revisi SNI 01-4480-1998) mewajibkan cabai segar sehat, utuh, bernas, padat (firm), bersih, bebas hama/penyakit, bebas memar suhu/kelembapan ekstrem, serta warna dan bentuk sesuai varietas.',
            'specs' => [
                ['Kelas Super', 'Bebas kerusakan · toleransi salah mutu <= 5%'],
                ['Kelas 1', 'Cacat ringan <= 5% · total toleransi <= 10%'],
                ['Kelas 2', 'Kerusakan <= 10% · total toleransi <= 15%'],
                ['Kode Ukuran Rawit', 'Kode 1 (<= 2 cm) & Kode 2 (2 < 4 cm)'],
            ],
            'actions' => [
                'Sortir hasil panen terpisah per varietas, kelas mutu (Super, Kelas 1, Kelas 2), dan kode panjang buah.',
                'Cabai rawit umumnya tergolong Kode 1 (<= 2 cm) hingga Kode 2 (2 < 4 cm), dan varietas panjang dapat masuk Kode 3 (4 < 8 cm).',
                'Panen saat tingkat kematangan seragam menggunakan wadah bersih agar buah tidak memar atau tergores.',
            ],
        ],
        [
            'code' => '06',
            'category' => 'sni',
            'title' => 'Keamanan Pangan, Kemasan & Admin',
            'subtitle' => 'Residu SNI 7313/7387, Permentan 22/2021, dan perawatan alat',
            'badge' => 'GAP & Label',
            'tone' => 'neutral',
            'icon' => 'info',
            'open' => false,
            'summary' => 'Penerapan budidaya hortikultura yang baik (Permentan No. 22 Tahun 2021, sejalan prinsip IndoGAP/SNI 8969) menjamin ketertelusuran produksi, kemasan higienis, serta batas aman residu kimia.',
            'specs' => [
                ['Residu pestisida', 'Sesuai BMR SNI 7313'],
                ['Cemaran logam berat', 'Sesuai batas aman SNI 7387'],
                ['Label kemasan SNI', 'Nama jenis, kelas, bobot, asal & pengemas'],
            ],
            'actions' => [
                'Catat setiap aplikasi pupuk dan pengendalian OPT; patuhi jeda waktu aman sebelum panen.',
                'Gunakan kemasan bersih berventilasi agar cabai tidak berembun dan tetap seragam satu mutu per wadah.',
                'Hubungi admin apabila probe tanah/suhu terbaca stagnan, selang tetes tersumbat, tandon bocor, atau pompa tidak merespons.',
            ],
        ],
    ];
@endphp

<div class="edu-stack">
    <section class="panel edu-sni-panel" aria-label="Ringkasan parameter SNI cabai rawit">
        <div class="panel-header">
            <div class="edu-sni-head">
                <x-badge tone="green" :dot="true">Cabai Rawit · SNI</x-badge>
                <span class="panel-subtitle">Rujukan cepat iklim &amp; mutu panen</span>
            </div>
            <span class="panel-subtitle">Permentan 22/2021</span>
        </div>
        <div class="edu-spec-grid">
            @foreach($quickSpecs as $spec)
                <article class="edu-spec-cell">
                    <div class="edu-spec-top">
                        <span class="icon-tile icon-tile--{{ $spec['tone'] }}"><x-icon :name="$spec['icon']" /></span>
                        <span class="edu-spec-label">{{ $spec['label'] }}</span>
                    </div>
                    <strong class="edu-spec-value">{{ $spec['value'] }}</strong>
                    <span class="edu-spec-note">{{ $spec['note'] }}</span>
                </article>
            @endforeach
        </div>
    </section>

    <div class="edu-filter-bar" role="group" aria-label="Filter topik edukasi">
        <button type="button" class="edu-filter-tab is-active" data-edu-filter="all" aria-pressed="true">Semua</button>
        <button type="button" class="edu-filter-tab" data-edu-filter="climate" aria-pressed="false">Iklim &amp; Air</button>
        <button type="button" class="edu-filter-tab" data-edu-filter="sni" aria-pressed="false">Mutu SNI</button>
    </div>

    <section class="panel panel-body" aria-label="Daftar panduan cabai rawit berstandar SNI">
        @foreach($topics as $topic)
            <details class="education-item" data-edu-category="{{ $topic['category'] }}" @if($topic['open']) open @endif>
                <summary>
                    <span class="icon-tile icon-tile--{{ $topic['tone'] }} edu-topic-icon"><x-icon :name="$topic['icon']" /></span>
                    <span class="edu-summary-copy">
                        <span class="edu-summary-title">{{ $topic['title'] }}</span>
                        <span class="edu-summary-sub">{{ $topic['subtitle'] }}</span>
                    </span>
                    <x-badge :tone="$topic['tone']">{{ $topic['badge'] }}</x-badge>
                    <x-icon name="chevron-down" class="education-chevron" />
                </summary>
                <div class="education-body">
                    <p>{{ $topic['summary'] }}</p>
                    <dl class="edu-spec-list">
                        @foreach($topic['specs'] as [$label, $val])
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd>{{ $val }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    <ul class="edu-action-list">
                        @foreach($topic['actions'] as $action)
                            <li>{{ $action }}</li>
                        @endforeach
                    </ul>
                </div>
            </details>
        @endforeach
    </section>

    <section class="panel panel-body edu-notice" aria-label="Catatan kalibrasi">
        <strong>Rujukan SNI &amp; Kalibrasi Kebun</strong>
        <p>Target lingkungan merujuk pedoman budidaya cabai rawit (Kementan/Permentan 22/2021) dan standar mutu buah SNI 4480:2016. Sesuaikan ambang otomatis di halaman Pengaturan setelah kalibrasi probe pada media tanam.</p>
    </section>
</div>

<script>
(() => {
    const buttons = document.querySelectorAll('[data-edu-filter]');
    const items = document.querySelectorAll('[data-edu-category]');
    if (!buttons.length || !items.length) return;
    buttons.forEach((button) => {
        button.addEventListener('click', () => {
            const selected = button.dataset.eduFilter || 'all';
            buttons.forEach((btn) => {
                const active = btn === button;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            let firstShown = null;
            let anyOpenVisible = false;
            items.forEach((item) => {
                const match = selected === 'all' || item.dataset.eduCategory === selected;
                item.hidden = !match;
                if (match && !firstShown) firstShown = item;
                if (match && item.open) anyOpenVisible = true;
            });
            if (firstShown && !anyOpenVisible) {
                firstShown.open = true;
            }
        });
    });
})();
</script>
@endsection
