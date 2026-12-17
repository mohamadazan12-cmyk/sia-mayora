/**
 * Vanilla JavaScript Utilities for SIA PT Mayora Indah Tbk
 * Provides Modal dialogs, Internal Confirmation Modal, Toast notifications,
 * Double-Submit prevention with Loading State recovery, and Unsaved Changes checks.
 */

(function () {
    'use strict';

    // 1. Modal Management
    window.openModal = function (modalId) {
        if (!modalId) return;
        var id = typeof modalId === 'string' ? modalId.replace(/^#/, '') : (modalId.id || '');
        var el = typeof modalId === 'string' ? document.getElementById(id) : modalId;
        if (el) {
            el.classList.add('active');
            el.classList.add('show');
            el.style.display = 'flex';
            document.body.style.overflow = 'hidden';
            var firstInput = el.querySelector('input:not([type=hidden]):not([readonly]):not([disabled]), textarea:not([readonly]):not([disabled]), select:not([disabled]), button.btn-primary');
            if (firstInput) {
                setTimeout(function () { firstInput.focus(); }, 100);
            }
        }
    };

    window.closeModal = function (modalId) {
        var el = typeof modalId === 'string' ? document.getElementById(modalId.replace(/^#/, '')) : modalId;
        if (el) {
            el.classList.remove('active');
            el.classList.remove('show');
            el.style.display = 'none';
            var allModals = document.querySelectorAll('.modal-backdrop, .modal-overlay, .modal');
            var stillOpen = false;
            for (var i = 0; i < allModals.length; i++) {
                var m = allModals[i];
                if (m !== el && m.style.display && m.style.display !== 'none') {
                    stillOpen = true;
                    break;
                }
            }
            if (!stillOpen) {
                document.body.style.overflow = '';
            }
        }
    };

    // Global click delegate for modal buttons & backdrop
    document.addEventListener('click', function (e) {
        var openBtn = e.target.closest('[data-modal-target], [data-target]');
        if (openBtn) {
            var targetId = openBtn.getAttribute('data-modal-target') || openBtn.getAttribute('data-target');
            if (targetId && (targetId.indexOf('modal') !== -1 || document.getElementById(targetId.replace(/^#/, '')))) {
                e.preventDefault();
                openModal(targetId.replace(/^#/, ''));
                return;
            }
        }

        var closeBtn = e.target.closest('[data-modal-close], .modal-close, [data-dismiss="modal"]');
        if (closeBtn) {
            var modal = closeBtn.closest('.modal-backdrop, .modal-overlay, .modal');
            if (modal && modal.id !== 'modal-session-timeout' && modal.id !== 'sia-confirm-modal') {
                e.preventDefault();
                closeModal(modal);
                return;
            }
        }

        // Click on dark backdrop itself (outside dialog)
        if (
            (e.target.classList.contains('modal-backdrop') || e.target.classList.contains('modal-overlay') || e.target.classList.contains('modal')) &&
            e.target.id !== 'modal-session-timeout' &&
            e.target.id !== 'sia-confirm-modal' &&
            e.target.style.display !== 'none'
        ) {
            closeModal(e.target);
        }
    });

    // Close visible modals on Escape key (excluding Auto Logout modal)
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' || e.keyCode === 27) {
            var confirmModal = document.getElementById('sia-confirm-modal');
            if (confirmModal && confirmModal.style.display === 'flex') {
                return; // handled by confirm modal handler
            }
            var modals = document.querySelectorAll('.modal-backdrop, .modal-overlay, .modal');
            modals.forEach(function (m) {
                if (m.id !== 'modal-session-timeout' && m.id !== 'sia-confirm-modal' && m.style.display && m.style.display !== 'none') {
                    closeModal(m);
                }
            });
        }
    });

    // 2. Toast Notifications
    window.siaToast = function (type, message, duration) {
        var container = document.getElementById('sia-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'sia-toast-container';
            document.body.appendChild(container);
        }
        var toast = document.createElement('div');
        var validType = ['success', 'error', 'warning', 'info'].indexOf(type) !== -1 ? type : 'info';
        toast.className = 'sia-toast sia-toast-' + validType;

        var msgSpan = document.createElement('div');
        msgSpan.style.flex = '1';
        msgSpan.textContent = message;

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'sia-toast-close';
        closeBtn.innerHTML = '&times;';
        closeBtn.setAttribute('aria-label', 'Tutup notifikasi');
        closeBtn.addEventListener('click', function () {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        });

        toast.appendChild(msgSpan);
        toast.appendChild(closeBtn);
        container.appendChild(toast);

        var ms = typeof duration === 'number' ? duration : 4500;
        if (ms > 0) {
            setTimeout(function () {
                if (toast.parentNode) toast.parentNode.removeChild(toast);
            }, ms);
        }
    };

    // 3. Loading State Helpers
    function setFormLoading(form, submitter) {
        if (!form) return;
        var submitButtons = form.querySelectorAll('button[type=submit], input[type=submit]');
        submitButtons.forEach(function (btn) {
            if (!btn.disabled) {
                if (!btn.hasAttribute('data-original-text')) {
                    btn.setAttribute('data-original-text', btn.tagName === 'BUTTON' ? btn.innerHTML : btn.value);
                }
                setTimeout(function () {
                    btn.disabled = true;
                    if (btn.tagName === 'BUTTON') {
                        btn.innerHTML = '<span class="sia-btn-spinner"></span>Memproses...';
                    } else {
                        btn.value = 'Memproses...';
                    }
                }, 20);
            }
        });
        if (submitter && submitter.name) {
            var existingHidden = form.querySelector('input[type="hidden"][data-sia-submitter="1"]');
            if (!existingHidden) {
                var hid = document.createElement('input');
                hid.type = 'hidden';
                hid.name = submitter.name;
                hid.value = submitter.value || '1';
                hid.setAttribute('data-sia-submitter', '1');
                form.appendChild(hid);
            }
        }
        form.setAttribute('data-submitted', 'true');

        // Safety recovery if request stalls or is aborted without page reload
        if (form._siaResetTimer) clearTimeout(form._siaResetTimer);
        form._siaResetTimer = setTimeout(function () {
            window.resetFormLoading(form);
        }, 20000);
    }

    window.resetFormLoading = function (form) {
        if (!form) return;
        if (form._siaResetTimer) {
            clearTimeout(form._siaResetTimer);
            form._siaResetTimer = null;
        }
        form.removeAttribute('data-submitted');
        form.removeAttribute('data-confirm-approved');
        var tempHid = form.querySelector('input[type="hidden"][data-sia-submitter="1"]');
        if (tempHid && tempHid.parentNode) tempHid.parentNode.removeChild(tempHid);

        var submitButtons = form.querySelectorAll('button[type=submit], input[type=submit]');
        submitButtons.forEach(function (btn) {
            btn.disabled = false;
            var orig = btn.getAttribute('data-original-text');
            if (orig !== null) {
                if (btn.tagName === 'BUTTON') {
                    btn.innerHTML = orig;
                } else {
                    btn.value = orig;
                }
            }
        });
    };

    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-submitted="true"]').forEach(function (f) {
            window.resetFormLoading(f);
        });
    });

    // 4. Reusable Internal Confirmation Modal (Replaces window.confirm)
    var activeConfirmResolve = null;
    var activeConfirmOptions = null;

    function closeConfirmModal(accepted) {
        var modal = document.getElementById('sia-confirm-modal');
        var okBtn = document.getElementById('sia-confirm-ok');
        if (okBtn) {
            okBtn.disabled = false;
            okBtn.textContent = (activeConfirmOptions && activeConfirmOptions.confirmText) || 'Konfirmasi';
        }
        if (modal) {
            window.closeModal(modal);
        }
        var resolver = activeConfirmResolve;
        activeConfirmResolve = null;
        activeConfirmOptions = null;
        if (typeof resolver === 'function') {
            resolver(!!accepted);
        }
    }

    function initConfirmModalBindings() {
        var modal = document.getElementById('sia-confirm-modal');
        if (!modal || modal.dataset.bound === '1') return;
        modal.dataset.bound = '1';

        var closeX = document.getElementById('sia-confirm-close-x');
        var cancelBtn = document.getElementById('sia-confirm-cancel');
        var okBtn = document.getElementById('sia-confirm-ok');

        if (closeX) {
            closeX.addEventListener('click', function () { closeConfirmModal(false); });
        }
        if (cancelBtn) {
            cancelBtn.addEventListener('click', function () { closeConfirmModal(false); });
        }
        if (okBtn) {
            okBtn.addEventListener('click', function () {
                if (okBtn.disabled) return;
                okBtn.disabled = true;
                okBtn.innerHTML = '<span class="sia-btn-spinner"></span>Memproses...';
                var opts = activeConfirmOptions;
                var resolver = activeConfirmResolve;
                activeConfirmResolve = null;
                activeConfirmOptions = null;
                if (opts && typeof opts.onConfirm === 'function') {
                    try {
                        opts.onConfirm();
                    } catch (err) {
                        console.error('Confirm callback error:', err);
                        window.siaToast('error', 'Terjadi kesalahan saat memproses tindakan.');
                    } finally {
                        okBtn.disabled = false;
                        okBtn.textContent = opts.confirmText || 'Konfirmasi';
                        window.closeModal(modal);
                    }
                } else {
                    window.closeModal(modal);
                }
                if (typeof resolver === 'function') {
                    resolver(true);
                }
            });
        }

        modal.addEventListener('click', function (e) {
            if (e.target === modal) {
                closeConfirmModal(false);
            }
        });

        document.addEventListener('keydown', function (e) {
            if ((e.key === 'Escape' || e.keyCode === 27) && modal.style.display === 'flex') {
                e.preventDefault();
                closeConfirmModal(false);
            }
        });
    }

    window.siaConfirm = function (options) {
        initConfirmModalBindings();
        var opts = typeof options === 'string' ? { message: options } : (options || {});
        var modal = document.getElementById('sia-confirm-modal');

        if (!modal) {
            return Promise.resolve(false);
        }

        if (activeConfirmResolve) {
            closeConfirmModal(false);
        }

        var headerEl = document.getElementById('sia-confirm-header');
        var titleEl = document.getElementById('sia-confirm-title');
        var objBox = document.getElementById('sia-confirm-object-box');
        var objEl = document.getElementById('sia-confirm-object');
        var msgEl = document.getElementById('sia-confirm-message');
        var okBtn = document.getElementById('sia-confirm-ok');

        var variant = opts.variant || 'danger';
        if (headerEl && titleEl && okBtn) {
            if (variant === 'warning') {
                headerEl.style.background = '#fffbeb';
                headerEl.style.borderBottomColor = '#fde68a';
                titleEl.style.color = '#92400e';
                okBtn.className = 'btn btn-warning btn-sm';
            } else if (variant === 'primary' || variant === 'success') {
                headerEl.style.background = '#FFF2F2';
                headerEl.style.borderBottomColor = '#fecaca';
                titleEl.style.color = '#b91c1c';
                okBtn.className = 'btn btn-primary btn-sm';
            } else {
                headerEl.style.background = '#fef2f2';
                headerEl.style.borderBottomColor = '#fecaca';
                titleEl.style.color = '#b91c1c';
                okBtn.className = 'btn btn-danger btn-sm';
            }
        }

        if (titleEl) titleEl.textContent = opts.title || 'Konfirmasi Tindakan';
        if (objBox && objEl) {
            if (opts.object) {
                objEl.textContent = opts.object;
                objBox.style.display = 'block';
            } else {
                objEl.textContent = '';
                objBox.style.display = 'none';
            }
        }
        if (msgEl) msgEl.textContent = opts.message || 'Apakah Anda yakin ingin melanjutkan tindakan ini?';
        if (okBtn) {
            okBtn.disabled = false;
            okBtn.textContent = opts.confirmText || 'Konfirmasi';
        }

        activeConfirmOptions = opts;
        window.openModal(modal);

        return new Promise(function (resolve) {
            activeConfirmResolve = resolve;
        });
    };

    window.confirmAction = function (message, formOrUrl) {
        window.siaConfirm({
            title: 'Konfirmasi Tindakan',
            message: message,
            onConfirm: function () {
                if (typeof formOrUrl === 'string') {
                    window.location.href = formOrUrl;
                } else if (formOrUrl && formOrUrl.submit) {
                    formOrUrl.setAttribute('data-confirm-approved', 'true');
                    setFormLoading(formOrUrl, null);
                    formOrUrl.submit();
                }
            }
        });
        return false;
    };

    // Intercept clicks on buttons/links with data-confirm
    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('button[data-confirm], input[type="submit"][data-confirm], a[data-confirm]');
        if (!trigger) return;

        var form = trigger.closest('form');
        if (form && form.getAttribute('data-submitted') === 'true') {
            e.preventDefault();
            return;
        }

        e.preventDefault();

        if (form && typeof form.reportValidity === 'function' && !form.reportValidity()) {
            return;
        }

        var msg = trigger.getAttribute('data-confirm') || 'Apakah Anda yakin ingin melanjutkan tindakan ini?';
        var title = trigger.getAttribute('data-confirm-title') || 'Konfirmasi Tindakan';
        var obj = trigger.getAttribute('data-confirm-object') || '';
        var variant = trigger.getAttribute('data-confirm-variant') || 'danger';
        var okText = trigger.getAttribute('data-confirm-btn') || 'Konfirmasi';

        window.siaConfirm({
            title: title,
            object: obj,
            message: msg,
            variant: variant,
            confirmText: okText,
            onConfirm: function () {
                if (trigger.tagName === 'A' && trigger.href) {
                    window.location.href = trigger.href;
                    return;
                }
                if (form) {
                    form.setAttribute('data-confirm-approved', 'true');
                    setFormLoading(form, trigger);
                    form.submit();
                }
            }
        });
    });

    // 5. Prevent Double Submit & Handle data-confirm on POST forms
    document.addEventListener('submit', function (e) {
        if (e.defaultPrevented) {
            return;
        }

        var form = e.target;
        if (!form || !form.method || form.method.toUpperCase() !== 'POST') {
            return;
        }

        if (form.getAttribute('data-submitted') === 'true') {
            e.preventDefault();
            return false;
        }

        if (form.hasAttribute('data-confirm') && form.getAttribute('data-confirm-approved') !== 'true') {
            e.preventDefault();
            var submitter = e.submitter || null;
            window.siaConfirm({
                title: form.getAttribute('data-confirm-title') || 'Konfirmasi Tindakan',
                object: form.getAttribute('data-confirm-object') || '',
                message: form.getAttribute('data-confirm') || 'Apakah Anda yakin ingin melanjutkan tindakan ini?',
                variant: form.getAttribute('data-confirm-variant') || 'danger',
                confirmText: form.getAttribute('data-confirm-btn') || 'Konfirmasi',
                onConfirm: function () {
                    form.setAttribute('data-confirm-approved', 'true');
                    setFormLoading(form, submitter);
                    form.submit();
                }
            });
            return false;
        }

        setFormLoading(form, e.submitter || null);
    });

    // 6. Unsaved form changes warning (Only for critical POST data-entry forms)
    var isFormDirty = false;
    document.addEventListener('input', function (e) {
        var form = e.target.closest('form');
        if (form && form.method && form.method.toUpperCase() === 'POST') {
            if (!form.classList.contains('filter-bar') && !form.classList.contains('form-filter') && !form.hasAttribute('data-no-dirty')) {
                isFormDirty = true;
            }
        }
    });
    document.addEventListener('submit', function (e) {
        if (!e.defaultPrevented) {
            isFormDirty = false;
        }
    });
    document.addEventListener('click', function (e) {
        if (e.target.closest('a, button[type="button"], .btn-secondary, [data-modal-close], .btn-cancel')) {
            isFormDirty = false;
        }
    });
    window.addEventListener('beforeunload', function (e) {
        if (isFormDirty) {
            var msg = 'Perubahan data yang Anda masukkan belum disimpan. Yakin ingin meninggalkan halaman?';
            e.returnValue = msg;
            return msg;
        }
    });

    // 7. Debounced Smart Search (auto-submit GET filter forms without losing cursor)
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[data-debounce-search], input.sia-smart-search').forEach(function (inp) {
            var timer = null;
            inp.addEventListener('input', function () {
                var form = inp.closest('form');
                if (!form || (form.method && form.method.toUpperCase() !== 'GET')) return;
                if (timer) clearTimeout(timer);
                timer = setTimeout(function () {
                    form.submit();
                }, 450);
            });
        });

        // 8. Ensure every required field has a visible red asterisk (*) on its label
        document.querySelectorAll('input[required], select[required], textarea[required]').forEach(function (ctrl) {
            if (ctrl.type === 'hidden') return;
            var label = null;
            if (ctrl.id) {
                label = document.querySelector('label[for="' + ctrl.id + '"]');
            }
            if (!label) {
                var grp = ctrl.closest('.form-group, .mb-3, .col, td, div');
                if (grp) {
                    label = grp.querySelector('label');
                }
            }
            if (!label) return;
            if (label.querySelector('.req-star, .text-danger')) return;
            var txt = label.textContent || '';
            if (/\*\s*$/.test(txt)) {
                label.innerHTML = label.innerHTML.replace(/\*\s*$/, '<span class="req-star" style="color:#dc2626;font-weight:700;">*</span>');
            } else {
                var afterContent = '';
                try { afterContent = window.getComputedStyle(label, '::after').content || ''; } catch (err) {}
                if (afterContent.indexOf('*') === -1) {
                    var star = document.createElement('span');
                    star.className = 'req-star';
                    star.style.color = '#dc2626';
                    star.style.fontWeight = '700';
                    star.textContent = ' *';
                    label.appendChild(star);
                }
            }
        });
    });
})();
