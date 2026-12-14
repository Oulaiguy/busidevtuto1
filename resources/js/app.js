import './bootstrap';

/*
 * Aides d'affichage côté navigateur. Les totaux et aperçus de saisie sont calculés ici,
 * sans aller-retour serveur (qui écraserait les champs tapés pendant la requête).
 * Le serveur recalcule et contrôle tout à l'enregistrement.
 */
window.aci = {
    /** « 1 200,50 », « 1.200,50 », « 1,200.50 » → 1200.5 ; vide ou invalide → NaN. */
    parse(value) {
        if (value === null || value === undefined) return NaN;
        let s = String(value).replace(/[\s  ]/g, '');
        if (s === '') return NaN;
        if (s.includes(',') && s.includes('.')) {
            s = s.lastIndexOf(',') > s.lastIndexOf('.') ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '');
        } else {
            s = s.replace(',', '.');
        }
        return /^-?\d*\.?\d+$/.test(s) ? Number(s) : NaN;
    },
    fmt(n, decimals = 0) {
        return Number.isFinite(n) ? n.toLocaleString('fr-FR', { maximumFractionDigits: decimals }) : '—';
    },
    /** Somme des champs [data-sum] contenus dans el. */
    sum(el) {
        return [...el.querySelectorAll('[data-sum]')].reduce((s, i) => {
            const v = window.aci.parse(i.value);
            return s + (Number.isFinite(v) ? v : 0);
        }, 0);
    },
    /** « 20, 18, 25 » → [20, 18, 25] */
    list(value) {
        return String(value || '').split(/[\s,;+]+/).filter(Boolean);
    },
};
