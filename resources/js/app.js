import Chart from 'chart.js/auto';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;
window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 80),
    wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'http') === 'https',
    enabledTransports: ['ws', 'wss'],
    authEndpoint: '/broadcasting/auth',
    auth: {
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
    },
});

const menuButton = document.querySelector('[data-menu-toggle]');
const sidebar = document.querySelector('#sidebar');
const appShell = document.querySelector('.app-shell');
const isMobileLayout = () => window.matchMedia('(max-width: 720px)').matches;

if (menuButton && sidebar && appShell) {
    const backdrop = document.createElement('div');
    backdrop.className = 'sidebar-backdrop';
    backdrop.hidden = true;
    appShell.appendChild(backdrop);

    const setExpanded = (expanded) => {
        menuButton.setAttribute('aria-expanded', String(expanded));
        menuButton.setAttribute('aria-label', expanded ? 'Sembunyikan menu' : 'Buka menu');
    };

    setExpanded(!isMobileLayout());

    menuButton.addEventListener('click', () => {
        if (isMobileLayout()) {
            const open = sidebar.classList.toggle('open');
            backdrop.hidden = !open;
            setExpanded(open);
        } else {
            const collapsed = appShell.classList.toggle('nav-collapsed');
            setExpanded(!collapsed);
        }
    });

    backdrop.addEventListener('click', () => {
        sidebar.classList.remove('open');
        backdrop.hidden = true;
        setExpanded(false);
    });
}

const chartPanel = document.querySelector('[data-telemetry-chart]');
if (chartPanel) {
    const canvas = chartPanel.querySelector('[data-chart-canvas]');
    const range = chartPanel.querySelector('[data-chart-range]');
    const empty = chartPanel.querySelector('[data-chart-empty]');
    let chart;
    const loadChart = async () => {
        const response = await fetch(`${chartPanel.dataset.readingsUrl}?range=${range.value}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) return;
        const { readings } = await response.json();
        empty.hidden = readings.length > 0;
        chart?.destroy();
        if (!readings.length) return;
        chart = new Chart(canvas, {
            type: 'line',
            data: {
                labels: readings.map((item) => new Date(item.recorded_at).toLocaleString('id-ID')),
                datasets: [
                    { label: 'Suhu (°C)', data: readings.map((item) => item.temperature_c), borderColor: '#ca8a04', yAxisID: 'climate' },
                    { label: 'Kelembapan (%)', data: readings.map((item) => item.humidity_pct), borderColor: '#15803d', yAxisID: 'climate' },
                    { label: 'Gas (ADC)', data: readings.map((item) => item.gas_adc), borderColor: '#7c3aed', yAxisID: 'gas' },
                ],
            },
            options: { responsive: true, maintainAspectRatio: false, scales: { gas: { position: 'right', grid: { drawOnChartArea: false } } } },
        });
    };
    range.addEventListener('change', loadChart);
    loadChart();

    const live = chartPanel.querySelector('[data-live-indicator]');
    const echo = window.Echo;
    if (echo && chartPanel.dataset.deviceId) {
        echo.private(`device.${chartPanel.dataset.deviceId}`)
            .listen('.telemetry.received', (payload) => {
                const t = payload.telemetry;
                const set = (key, value) => {
                    const node = document.querySelector(`[data-metric="${key}"]`);
                    if (node) node.textContent = value;
                };
                set('temperature_c', `${Number(t.temperature_c).toFixed(1)} °C`);
                set('humidity_pct', `${Number(t.humidity_pct).toFixed(1)}%`);
                set('gas_adc', t.gas_adc);
                set('status', 'Online');
                if (t.fan_state) {
                    updateFanUI(chartPanel.dataset.deviceId, t.fan_state);
                }
                if (live) live.textContent = `Langsung · ${new Date(t.received_at).toLocaleTimeString('id-ID')}`;
                if (chart && chart.data.datasets.length) {
                    chart.data.labels.push(new Date(t.received_at).toLocaleString('id-ID'));
                    chart.data.datasets[0].data.push(t.temperature_c);
                    chart.data.datasets[1].data.push(t.humidity_pct);
                    chart.data.datasets[2].data.push(t.gas_adc);
                    if (chart.data.labels.length > 120) {
                        chart.data.labels.shift();
                        chart.data.datasets.forEach((d) => d.data.shift());
                    }
                    chart.update('none');
                }
            });
        if (live) live.textContent = 'Kanal langsung aktif';
    } else if (live) {
        live.textContent = 'Mode polling (Echo tak tersedia)';
    }
}

const activityList = document.querySelector('[data-activity-list]');
if (window.Echo && activityList) {
    window.Echo.private('dashboard').listen('.detection.updated', (payload) => {
        const row = document.createElement('a');
        row.className = 'activity';
        row.href = `/detections/${payload.id}`;
        row.innerHTML = `<span>${new Date().toTimeString().slice(0, 5)}</span><b>${payload.dominant_class ?? payload.status}</b><small>realtime</small>`;
        activityList.prepend(row);
        while (activityList.children.length > 5) activityList.lastElementChild.remove();
    });
}

const uploadForm = document.querySelector('.upload-form');
uploadForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = uploadForm.querySelector('button[type="submit"]');
    const label = button.textContent;
    button.disabled = true;
    button.textContent = 'Mengunggah…';
    try {
        const response = await fetch(uploadForm.action, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            body: new FormData(uploadForm),
        });
        const body = await response.json();
        if (response.ok && body.detection_id) {
            button.textContent = 'Menganalisis…';
            window.location.href = `/detections/${body.detection_id}`;
            return;
        }
        const message = body.errors?.image?.[0] ?? body.error?.message ?? 'Upload gagal.';
        alert(message);
        button.textContent = label;
        button.disabled = false;
    } catch {
        alert('Server tidak dapat dihubungi.');
        button.textContent = label;
        button.disabled = false;
    }
});

const captureForms = document.querySelectorAll('[data-capture-form]');
const resetCaptureForm = (captureForm, message) => {
    const button = captureForm.querySelector('button');
    const status = captureForm.querySelector('[data-capture-status]');
    if (status && message) status.textContent = message;
    if (button) {
        button.disabled = false;
        button.textContent = captureForm.dataset.buttonLabel ?? 'Minta Capture';
    }
    delete captureForm.dataset.pendingRequestId;
};

captureForms.forEach((captureForm) => {
    captureForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = captureForm.querySelector('button');
        const status = captureForm.querySelector('[data-capture-status]');
        captureForm.dataset.buttonLabel = button.textContent;
        button.disabled = true;
        if (status) status.textContent = 'Mengirim perintah…';
        try {
            const response = await fetch(captureForm.action, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
            });
            const body = await response.json();
            if (status) status.textContent = response.ok ? `Permintaan ${body.request_id} dikirim.` : body.error?.message ?? 'Perintah gagal dikirim.';
            button.disabled = response.status === 202;
            if (response.status === 202) {
                button.textContent = 'Terkirim…';
                captureForm.dataset.pendingRequestId = body.request_id;
                // Fallback bila realtime tidak tersedia: server menutup permintaan kedaluwarsa setelah 2 menit.
                setTimeout(() => {
                    if (captureForm.dataset.pendingRequestId === body.request_id) {
                        resetCaptureForm(captureForm, 'Permintaan selesai atau kedaluwarsa — kamera siap menerima perintah lagi.');
                    }
                }, 135000);
            }
        } catch {
            if (status) status.textContent = 'Server tidak dapat dihubungi.';
            button.disabled = false;
            button.textContent = captureForm.dataset.buttonLabel;
        }
    });
});

if (window.Echo && captureForms.length) {
    window.Echo.private('dashboard').listen('.detection.updated', (payload) => {
        if (!payload.capture_request_id || !['completed', 'failed'].includes(payload.status)) return;
        captureForms.forEach((captureForm) => {
            if (captureForm.dataset.pendingRequestId !== payload.capture_request_id) return;
            const message = payload.status === 'completed'
                ? `Deteksi selesai (${payload.dominant_class ?? 'unknown'}). Kamera siap menerima perintah lagi.`
                : 'Deteksi gagal diproses. Kamera siap menerima perintah lagi.';
            resetCaptureForm(captureForm, message);
        });
    });
}

document.querySelectorAll('[data-rotate-token-form]').forEach((rotateForm) => {
    rotateForm.addEventListener('submit', (event) => {
        if (!window.confirm('Buat ulang token? Token lama langsung tidak berlaku — perangkat kamera harus diperbarui dengan token baru.')) {
            event.preventDefault();
        }
    });
});

document.querySelectorAll('.copy-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
        const value = btn.dataset.copy ?? '';
        const originalLabel = btn.textContent;
        try {
            await navigator.clipboard.writeText(value);
            btn.textContent = 'Tersalin';
        } catch {
            btn.textContent = 'Gagal';
        }
        setTimeout(() => { btn.textContent = originalLabel; }, 1500);
    });
});

document.querySelectorAll('[data-mqtt-test-form]').forEach((mqttForm) => {
    mqttForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = mqttForm.querySelector('button');
        const status = mqttForm.querySelector('[data-mqtt-test-status]');
        const originalLabel = button.textContent;
        const setStatus = (text, kind) => {
            if (!status) return;
            status.textContent = text;
            status.classList.remove('ok', 'err');
            if (kind) status.classList.add(kind);
        };
        button.disabled = true;
        setStatus('Menguji koneksi…', null);
        try {
            const response = await fetch(mqttForm.action, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
            });
            const body = await response.json();
            setStatus(body.message ?? 'Hasil tidak diketahui.', body.ok ? 'ok' : 'err');
        } catch {
            setStatus('Server tidak dapat dihubungi.', 'err');
        } finally {
            button.disabled = false;
            button.textContent = originalLabel;
        }
    });
});

const updateFanUI = (deviceId, state) => {
    if (!state) return;
    const isOn = String(state).toLowerCase() === 'on';

    document.querySelectorAll(`[data-fan-badge][data-device-id="${deviceId}"]`).forEach((badge) => {
        badge.textContent = isOn ? 'ON' : 'OFF';
        badge.className = `badge ${isOn ? 'green' : 'gray'}`;
    });

    document.querySelectorAll(`[data-fan-container][data-device-id="${deviceId}"], [data-fan-form][data-device-id="${deviceId}"]`).forEach((container) => {
        const btn = container.querySelector('[data-fan-btn]');
        const targetInput = container.querySelector('[data-fan-target-input]');
        const status = container.querySelector('[data-fan-status]');

        if (btn) {
            const isSmall = btn.classList.contains('small-button');
            btn.textContent = isSmall ? (isOn ? 'Matikan' : 'Nyalakan') : (isOn ? 'Matikan Kipas' : 'Nyalakan Kipas');
            btn.className = `button ${isOn ? 'secondary' : 'primary'}${isSmall ? ' small-button' : ''}`;
        }
        if (targetInput) {
            targetInput.value = isOn ? 'off' : 'on';
        }
        if (status) {
            status.textContent = isOn ? 'Kipas sedang menyala.' : 'Kipas sedang mati.';
        }
    });
};

document.querySelectorAll('[data-fan-form]').forEach((fanForm) => {
    fanForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = fanForm.querySelector('[data-fan-btn]');
        const status = fanForm.querySelector('[data-fan-status]');
        const deviceId = fanForm.dataset.deviceId || fanForm.closest('[data-device-id]')?.dataset.deviceId;

        if (button) button.disabled = true;
        if (status) status.textContent = 'Mengirim perintah…';

        try {
            const formData = new FormData(fanForm);
            const response = await fetch(fanForm.action, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                },
                body: formData,
            });
            const body = await response.json();
            if (response.ok && body.fan_state) {
                if (status) status.textContent = body.message ?? `Perintah (${body.fan_state.toUpperCase()}) terkirim.`;
                if (deviceId) {
                    updateFanUI(deviceId, body.fan_state);
                }
            } else {
                if (status) status.textContent = body.error?.message ?? 'Gagal mengirim perintah.';
            }
        } catch {
            if (status) status.textContent = 'Server tidak dapat dihubungi.';
        } finally {
            if (button) button.disabled = false;
        }
    });
});
