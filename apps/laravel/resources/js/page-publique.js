/**
 * Interactions performantes (ES native, sans framework lourd) pour :
 * 1. Onglets accessibles de « Gestion de la page publique » (clavier, hash, beforematch, fade).
 * 2. Modales natives `<dialog>` avec fallback light-dismiss (Safari) et prévisualisation live d'images.
 * 3. Interrupteurs `<input type="checkbox" switch>` avec fallback accessible Chrome/Firefox.
 */

const initTabs = () => {
    const preferenceReduite = window.matchMedia('(prefers-reduced-motion: reduce)');

    for (const root of document.querySelectorAll('[data-pp-tabs]')) {
        const barre = root.querySelector('.pp-onglets-barre');
        const tablist = root.querySelector('[role="tablist"]');
        const tabs = [...root.querySelectorAll('[role="tab"]')];
        const panels = [...root.querySelectorAll('[role="tabpanel"]')];
        if (!tablist || tabs.length === 0) continue;

        let activeIndex = Math.max(0, tabs.findIndex((t) => t.getAttribute('aria-selected') === 'true'));

        const centrerOnglet = (tab) => {
            if (tablist.scrollWidth <= tablist.clientWidth + 1) return;
            const rListe = tablist.getBoundingClientRect();
            const rTab = tab.getBoundingClientRect();
            const marge = 36;
            let cible = null;
            if (rTab.left < rListe.left + marge) {
                cible = tablist.scrollLeft - (rListe.left + marge - rTab.left);
            } else if (rTab.right > rListe.right - marge) {
                cible = tablist.scrollLeft + (rTab.right - (rListe.right - marge));
            }
            if (cible !== null) {
                tablist.scrollTo({
                    left: Math.max(0, cible),
                    behavior: preferenceReduite.matches ? 'auto' : 'smooth',
                });
            }
        };

        const animerPanneau = (panel, direction) => {
            panel.removeAttribute('data-entree');
            void panel.offsetWidth;
            panel.setAttribute('data-entree', direction);
            const cible = panel.querySelector(':scope > .pp-col') ?? panel;
            cible.addEventListener('animationend', () => panel.removeAttribute('data-entree'), { once: true });
        };

        const select = (tab, { focus = false, updateHash = false, animate = true, alignScroll = false } = {}) => {
            const nextIndex = tabs.indexOf(tab);
            if (nextIndex === -1) return;
            const targetId = tab.dataset.panel;
            const showAll = targetId === 'tout';
            const sameTab = nextIndex === activeIndex;
            const direction = showAll ? 'tout' : (nextIndex >= activeIndex ? 'avant' : 'arriere');
            activeIndex = nextIndex;

            for (const t of tabs) {
                const active = t === tab;
                t.setAttribute('aria-selected', active ? 'true' : 'false');
                t.tabIndex = active ? 0 : -1;
            }
            for (const p of panels) {
                const active = showAll || p.id === targetId;
                if (active) {
                    p.removeAttribute('hidden');
                    if (animate && !sameTab) {
                        animerPanneau(p, direction);
                    }
                } else {
                    p.removeAttribute('data-entree');
                    p.setAttribute('hidden', 'until-found');
                }
            }
            if (focus) {
                tab.focus();
            }
            centrerOnglet(tab);

            // Si la barre d'onglets était épinglée en haut, ramener doucement le contenu sous la barre.
            if (alignScroll && !sameTab && barre) {
                const decalageSticky = parseFloat(getComputedStyle(barre).top) || 0;
                const hautRacine = root.getBoundingClientRect().top;
                if (hautRacine < decalageSticky - 6) {
                    const cibleY = Math.max(0, window.scrollY + hautRacine - decalageSticky - 8);
                    window.scrollTo({
                        top: cibleY,
                        behavior: preferenceReduite.matches ? 'auto' : 'smooth',
                    });
                }
            }

            if (updateHash && targetId) {
                if (showAll) {
                    history.replaceState(null, '', window.location.pathname + window.location.search);
                } else {
                    history.replaceState(null, '', `#${targetId}`);
                }
            }
        };

        for (const tab of tabs) {
            tab.addEventListener('click', () => select(tab, { updateHash: true, animate: true, alignScroll: true }));
        }

        tablist.addEventListener('keydown', (e) => {
            const current = tabs.indexOf(document.activeElement);
            if (current === -1) return;
            let next = current;
            if (e.key === 'ArrowRight') next = (current + 1) % tabs.length;
            else if (e.key === 'ArrowLeft') next = (current - 1 + tabs.length) % tabs.length;
            else if (e.key === 'Home') next = 0;
            else if (e.key === 'End') next = tabs.length - 1;
            else return;

            e.preventDefault();
            select(tabs[next], { focus: true, updateHash: true, animate: true, alignScroll: true });
        });

        // Synchroniser la sélection quand la recherche native du navigateur (Ctrl+F) révèle un panneau caché.
        for (const panel of panels) {
            panel.addEventListener('beforematch', () => {
                const owner = tabs.find((t) => t.dataset.panel === panel.id);
                if (owner) select(owner, { animate: false });
            });
        }

        // Ombre discrète quand la barre d'onglets s'épingle au défilement.
        if (barre) {
            let frame = 0;
            const majOmbre = () => {
                frame = 0;
                const topSticky = parseFloat(getComputedStyle(barre).top) || 0;
                barre.classList.toggle('est-collee', barre.getBoundingClientRect().top <= topSticky + 1);
            };
            const planifier = () => {
                if (!frame) frame = window.requestAnimationFrame(majOmbre);
            };
            window.addEventListener('scroll', planifier, { passive: true });
            majOmbre();
        }

        // Restaurer l'onglet ciblé dans l'URL si présent.
        const hash = window.location.hash.slice(1);
        if (hash) {
            const matching = tabs.find((t) => t.dataset.panel === hash);
            if (matching) select(matching, { animate: false });
        }
    }
};

const initDialogs = () => {
    const supportsClosedBy = 'closedBy' in HTMLDialogElement.prototype;

    for (const trigger of document.querySelectorAll('[data-ouvrir-dialog]')) {
        trigger.addEventListener('click', () => {
            const parentPopover = trigger.closest('[popover]');
            if (parentPopover && typeof parentPopover.hidePopover === 'function') {
                try { parentPopover.hidePopover(); } catch {}
            }
            const dialog = document.getElementById(trigger.dataset.ouvrirDialog);
            if (dialog instanceof HTMLDialogElement && !dialog.open) {
                dialog.showModal();
            }
        });
    }

    for (const dialog of document.querySelectorAll('dialog.pp-dialog')) {
        dialog.addEventListener('close', () => {
            dialog.returnValue = '';
        });

        for (const closeBtn of dialog.querySelectorAll('[data-fermer-dialog]')) {
            closeBtn.addEventListener('click', () => dialog.close());
        }

        // Fallback progressif pour closedby="any" (Safari) — test sur coordonnées pointerdown/pointerup.
        if (!supportsClosedBy && dialog.getAttribute('closedby') === 'any') {
            const isOutside = (e) => {
                const r = dialog.getBoundingClientRect();
                return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
            };
            let pressedOutside = false;
            dialog.addEventListener('pointerdown', (e) => {
                pressedOutside = isOutside(e);
            });
            dialog.addEventListener('pointerup', (e) => {
                if (pressedOutside && isOutside(e)) dialog.close();
                pressedOutside = false;
            });
        }
    }
};

const initDropzones = () => {
    for (const zone of document.querySelectorAll('[data-pp-dropzone]')) {
        const input = zone.querySelector('input[type="file"]');
        const preview = zone.querySelector('.pp-dropzone-apercu');
        const meta = zone.querySelector('.pp-dropzone-meta');
        if (!input || !preview) continue;

        let activeUrl = null;
        const showFile = (file) => {
            if (activeUrl) URL.revokeObjectURL(activeUrl);
            if (!file) {
                zone.classList.remove('a-apercu');
                preview.removeAttribute('src');
                if (meta) meta.textContent = zone.dataset.placeholder || 'Formats JPG, PNG ou WebP.';
                return;
            }
            activeUrl = URL.createObjectURL(file);
            preview.src = activeUrl;
            zone.classList.add('a-apercu');
            if (meta) {
                const ko = Math.max(1, Math.round(file.size / 1024));
                meta.textContent = `${file.name} (${ko} Ko)`;
            }
        };

        input.addEventListener('change', () => showFile(input.files?.[0] ?? null));

        ['dragenter', 'dragover'].forEach((evt) => {
            zone.addEventListener(evt, (e) => {
                e.preventDefault();
                zone.classList.add('est-survolee');
            });
        });
        ['dragleave', 'drop'].forEach((evt) => {
            zone.addEventListener(evt, () => zone.classList.remove('est-survolee'));
        });
        zone.addEventListener('drop', (e) => {
            e.preventDefault();
            const file = e.dataTransfer?.files?.[0];
            if (file && input) {
                const dt = new DataTransfer();
                dt.items.add(file);
                input.files = dt.files;
                showFile(file);
            }
        });
    }
};

const initSwitches = () => {
    const nativeSwitch = 'switch' in HTMLInputElement.prototype;
    for (const input of document.querySelectorAll('input[type="checkbox"][switch]')) {
        if (!nativeSwitch) {
            input.setAttribute('role', 'switch');
            input.setAttribute('data-switch-custom', '1');
        }
    }

    for (const form of document.querySelectorAll('[data-admin-options-form]')) {
        const counter = form.closest('.admin-options-carte')?.querySelector('[data-options-compteur]')
            ?? form.querySelector('[data-options-compteur]');
        const switches = [...form.querySelectorAll('input[type="checkbox"][switch]')];
        const update = () => {
            if (!counter) return;
            const actifs = switches.filter((s) => s.checked).length;
            counter.textContent = `${actifs} sur ${switches.length} actives`;
        };
        switches.forEach((s) => s.addEventListener('change', update));
        update();
    }
};

const initPopovers = () => {
    const supportsAnchor = typeof CSS !== 'undefined' && CSS.supports && CSS.supports('position-anchor: --a');

    for (const popover of document.querySelectorAll('.pp-menu-popover[popover]')) {
        if (!popover.id) continue;
        const trigger = document.querySelector(`[popovertarget="${CSS.escape(popover.id)}"]`);
        if (!trigger) continue;

        const positionFallback = () => {
            if (supportsAnchor) return;
            const tr = trigger.getBoundingClientRect();
            const pw = popover.offsetWidth || 248;
            const ph = popover.offsetHeight || 220;
            const gap = 7;
            let left = Math.min(Math.max(8, tr.right - pw), window.innerWidth - pw - 8);
            let top = tr.bottom + gap;
            if (top + ph > window.innerHeight - 8 && tr.top - gap - ph >= 8) {
                top = tr.top - gap - ph;
            }
            popover.style.left = `${Math.round(left)}px`;
            popover.style.top = `${Math.round(top)}px`;
        };

        popover.addEventListener('toggle', (e) => {
            if (e.newState === 'open') {
                positionFallback();
            }
        });

        for (const link of popover.querySelectorAll('a[href^="#"]')) {
            link.addEventListener('click', () => {
                if (typeof popover.hidePopover === 'function') {
                    try { popover.hidePopover(); } catch {}
                }
            });
        }
    }
};

document.addEventListener('DOMContentLoaded', () => {
    initTabs();
    initDialogs();
    initPopovers();
    initDropzones();
    initSwitches();
});
