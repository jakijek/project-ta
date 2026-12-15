<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>BananaSense · Monitoring Kematangan Pisang</title>
@vite(['resources/css/app.css'])
</head>
<body>
<div class="public">
<nav class="public-nav">
<a class="brand" href="{{ route('landing') }}"><span class="logo-mark"><img src="{{ asset('images/logo-mark.png') }}" alt=""></span>BananaSense</a>
<div class="public-links"><a href="#cara">Cara Kerja</a><a href="{{ route('login') }}" class="button secondary">Masuk</a></div>
</nav>
<main>
<section class="hero">
<div>
<div class="kicker">Monitoring Kematangan Pisang Berbasis IoT</div>
<h1>Pantau kondisi pisang secara real-time.</h1>
<p>Telemetry lingkungan dan analisis visual YOLO dalam satu alur lokal yang transparan, dari sensor node hingga histori deteksi.</p>
<div class="hero-actions"><a class="button primary" href="{{ route('login') }}">Masuk ke Dashboard</a><a class="button secondary" href="#cara">Pelajari Sistem</a></div>
<div class="tech-note">Sensor Node · ESP32-CAM · MQTT · YOLO · Laravel</div>
</div>
<div class="hero-preview"><img class="hero-media" src="{{ asset('images/hero-system.png') }}" alt="Ilustrasi sistem monitoring BananaSense" loading="lazy"><div class="preview-caption">Dari pembacaan sensor hingga analisis citra</div></div>
</section>
<section class="landing-section" id="cara">
<div class="section-head"><div class="kicker">Alur Sistem</div><h2>Bagaimana Sistem Bekerja</h2><p>Sensor node membaca kondisi, camera node menangkap citra, lalu Laravel menyimpan dan menganalisis datanya.</p></div>
<img class="how-banner" src="{{ asset('images/how-it-works.png') }}" alt="Ilustrasi alur kerja sistem monitoring BananaSense" loading="lazy">
<div class="process">
@foreach([['Sensor node membaca kondisi','ESP32 Dev Module membaca suhu, kelembapan, dan gas dari ruang penyimpanan.'],['ESP32-CAM menangkap citra','Kamera mengambil gambar saat dipicu melalui MQTT, lalu mengunggahnya ke server.'],['Laravel menyimpan histori','Telemetry dan hasil analisis tercatat rapi serta siap diekspor kapan pun.'],['YOLO menganalisis citra','Checkpoint lokal menilai tingkat kematangan dari setiap gambar yang masuk.']] as $step)
<div class="process-step"><span class="step-num">{{ $loop->iteration }}</span><h3>{{ $step[0] }}</h3><p>{{ $step[1] }}</p></div>
@endforeach
</div>
</section>
<section class="landing-section">
<div class="section-head"><div class="kicker">Parameter</div><h2>Parameter yang Dipantau</h2></div>
<div class="param-grid">
<article class="param"><span class="param-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 14.76V3.5a2.5 2.5 0 0 0-5 0v11.26a4.5 4.5 0 1 0 5 0z"/></svg></span><h3>Suhu</h3><p>Temperatur ruang penyimpanan.</p></article>
<article class="param"><span class="param-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22a7 7 0 0 0 7-7c0-2-1-3.9-3-5.5s-3.5-4-4-6.5c-.5 2.5-2 4.9-4 6.5C6 11.1 5 13 5 15a7 7 0 0 0 7 7z"/></svg></span><h3>Kelembapan</h3><p>Kondisi kelembapan lingkungan.</p></article>
<article class="param"><span class="param-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2"/><path d="M9.6 4.6A2 2 0 1 1 11 8H2"/><path d="M12.6 19.4A2 2 0 1 0 14 16H2"/></svg></span><h3>Gas / VOC</h3><p>Nilai ADC relatif sebagai pemicu pemeriksaan.</p></article>
<article class="param"><span class="param-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg></span><h3>Kondisi Visual</h3><p>Citra dianalisis dengan checkpoint lokal.</p></article>
</div>
</section>
</main>
<footer class="footer"><span class="brand"><span class="logo-mark"><img src="{{ asset('images/logo-mark.png') }}" alt=""></span>BananaSense</span><span>Monitoring IoT + computer vision untuk kondisi buah pisang.</span><span>© 2026 BananaSense</span></footer>
</div>
</body>
</html>