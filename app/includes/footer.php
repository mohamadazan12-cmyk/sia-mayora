<?php
/**
 * Main Layout Footer
 * PT Mayora Indah Tbk. - Sistem Informasi Akuntansi & Operasional
 */
?>
        </section>
        <footer style="padding: 10px 22px; font-size: 11px; color: #9ca3af; border-top: 1px solid #e5e7eb; background-color: #ffffff; display: flex; justify-content: space-between; align-items: center;">
            <span>&copy; <?= date('Y') ?> PT Mayora Indah Tbk. &bull; Sistem Informasi Akuntansi &amp; Operasional</span>
            <span>Pabrik Tangerang &bull; v1.0</span>
        </footer>
    </div>
</div>

<!-- Global Toast Notification Container -->
<div id="sia-toast-container" aria-live="polite" aria-atomic="true"></div>

<!-- Global Reusable Internal Confirmation Modal (z-index 9998, below Auto Logout 9999) -->
<div id="sia-confirm-modal" class="modal-backdrop" style="display:none; z-index:9998;" role="dialog" aria-modal="true" aria-labelledby="sia-confirm-title">
    <div class="modal-dialog modal-sm" style="max-width:460px;">
        <div class="modal-header" id="sia-confirm-header" style="background:#FFF2F2; border-bottom:1px solid #fecaca;">
            <h3 class="modal-title" id="sia-confirm-title" style="color:#b91c1c; font-size:15px;">Konfirmasi Tindakan</h3>
            <button type="button" class="modal-close" id="sia-confirm-close-x" aria-label="Tutup">&times;</button>
        </div>
        <div class="modal-body" style="padding:18px 20px;">
            <div id="sia-confirm-object-box" style="display:none; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; margin-bottom:12px; font-size:13px; color:#0f172a;">
                <div style="font-size:11px; color:#64748b; text-transform:uppercase; font-weight:600; margin-bottom:2px;">Objek / Transaksi</div>
                <div id="sia-confirm-object" style="font-weight:700;"></div>
            </div>
            <p id="sia-confirm-message" style="margin:0; font-size:13.5px; color:#334155; line-height:1.55;"></p>
        </div>
        <div class="modal-footer" style="display:flex; justify-content:flex-end; gap:8px; padding:12px 20px; border-top:1px solid #e2e8f0; background:#f8fafc;">
            <button type="button" class="btn btn-secondary btn-sm" id="sia-confirm-cancel">Batal</button>
            <button type="button" class="btn btn-primary btn-sm" id="sia-confirm-ok" style="min-width:110px;">Konfirmasi</button>
        </div>
    </div>
</div>

<?php if (function_exists('isLoggedIn') && !empty($_SESSION['user_id'])): ?>
<!-- Auto-Logout Inactivity Warning Modal -->
<div id="modal-session-timeout" class="modal-backdrop" style="display:none; z-index:9999;">
    <div class="modal-dialog" style="max-width:440px;">
        <div class="modal-header" style="background:#fef3c7; border-bottom:1px solid #fde68a;">
            <h3 style="margin:0; font-size:15px; color:#92400e;">&#9200; Peringatan Sesi Akan Berakhir</h3>
        </div>
        <div class="modal-body" style="padding:18px 20px;">
            <p style="margin:0 0 10px; font-size:13.5px; color:#374151; line-height:1.5;">
                Tidak ada aktivitas yang terdeteksi. Demi keamanan akun Anda, sesi akan berakhir otomatis dalam
                <strong id="session-countdown-sec" style="color:#dc2626; font-size:15px;">60</strong> detik.
            </p>
            <p style="margin:0; font-size:12px; color:#6b7280;">
                Klik <strong>Lanjutkan Sesi</strong> untuk tetap bekerja, atau <strong>Logout Sekarang</strong> untuk keluar.
            </p>
        </div>
        <div class="modal-footer" style="display:flex; justify-content:flex-end; gap:8px; padding:12px 20px; border-top:1px solid #e5e7eb;">
            <a href="index.php?page=logout" class="btn btn-secondary btn-sm" id="btn-session-logout-now">Logout Sekarang</a>
            <button type="button" class="btn btn-primary btn-sm" id="btn-session-extend">Lanjutkan Sesi</button>
        </div>
    </div>
</div>
<script>
(function() {
    var TIMEOUT_SEC = <?= (int)(function_exists('getSessionTimeoutSeconds') ? getSessionTimeoutSeconds() : 900) ?>;
    var WARN_BEFORE_SEC = Math.min(60, Math.max(10, Math.floor(TIMEOUT_SEC / 3)));
    if (TIMEOUT_SEC >= 120) WARN_BEFORE_SEC = 60;
    var CSRF_TOKEN = <?= json_encode(function_exists('generateCsrfToken') ? generateCsrfToken() : '') ?>;
    var STORAGE_ACTIVITY_KEY = 'sia_mayora_last_activity';
    var STORAGE_LOGOUT_KEY = 'sia_mayora_force_logout';

    var modal = document.getElementById('modal-session-timeout');
    var countdownEl = document.getElementById('session-countdown-sec');
    var btnExtend = document.getElementById('btn-session-extend');
    var lastLocalWrite = 0;
    var lastActivityMs = Date.now();
    try { localStorage.setItem(STORAGE_ACTIVITY_KEY, String(lastActivityMs)); } catch (e) {}

    function recordActivity() {
        // Do not auto-dismiss warning modal just by moving mouse; require clicking "Lanjutkan Sesi" when modal is visible
        if (modal && modal.style.display === 'flex') return;
        var now = Date.now();
        lastActivityMs = now;
        if (now - lastLocalWrite > 3000) {
            lastLocalWrite = now;
            try { localStorage.setItem(STORAGE_ACTIVITY_KEY, String(now)); } catch (e) {}
        }
    }

    ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart', 'click'].forEach(function(evt) {
        document.addEventListener(evt, recordActivity, { passive: true });
    });

    window.addEventListener('storage', function(e) {
        if (e.key === STORAGE_LOGOUT_KEY && e.newValue) {
            window.location.href = 'index.php?page=login&timeout=1';
        } else if (e.key === STORAGE_ACTIVITY_KEY && e.newValue) {
            var ts = parseInt(e.newValue, 10);
            if (!isNaN(ts) && ts > lastActivityMs) {
                lastActivityMs = ts;
                if (modal && modal.style.display === 'flex') {
                    modal.style.display = 'none';
                }
            }
        }
    });

    function triggerAutoLogout() {
        try { localStorage.setItem(STORAGE_LOGOUT_KEY, String(Date.now())); } catch (e) {}
        window.location.href = 'index.php?page=logout&reason=timeout';
    }

    if (btnExtend) {
        btnExtend.addEventListener('click', function() {
            btnExtend.disabled = true;
            var body = new URLSearchParams({ csrf_token: CSRF_TOKEN });
            fetch('index.php?page=session_ping', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            }).then(function(r) {
                if (r.status === 401) {
                    triggerAutoLogout();
                    return;
                }
                lastActivityMs = Date.now();
                try { localStorage.setItem(STORAGE_ACTIVITY_KEY, String(lastActivityMs)); } catch (e) {}
                if (modal) modal.style.display = 'none';
                btnExtend.disabled = false;
            }).catch(function() {
                btnExtend.disabled = false;
            });
        });
    }

    setInterval(function() {
        var stored = lastActivityMs;
        try {
            var s = parseInt(localStorage.getItem(STORAGE_ACTIVITY_KEY) || '0', 10);
            if (!isNaN(s) && s > stored) stored = s;
        } catch (e) {}
        var elapsedSec = Math.floor((Date.now() - stored) / 1000);
        var remaining = TIMEOUT_SEC - elapsedSec;

        if (remaining <= 0) {
            triggerAutoLogout();
            return;
        }
        if (remaining <= WARN_BEFORE_SEC) {
            if (modal && modal.style.display !== 'flex') {
                modal.style.display = 'flex';
            }
            if (countdownEl) {
                countdownEl.textContent = String(remaining);
            }
        }
    }, 1000);
})();
</script>
<?php endif; ?>

<script src="js/app.js?v=20261202"></script>
</body>
</html>
