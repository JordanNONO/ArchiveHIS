/**
 * Outils de la page « À traiter » : durées, échéances et libellés qui ne
 * dépendent d'aucun composant.
 */

export const FAMILLES = ['documents', 'courriers', 'appels', 'cheques'];

/** Type attendu par le serveur pour relancer (voir TraitementController::cible). */
export const TYPE_RELANCE = { documents: 'document', courriers: 'courrier', appels: 'appel' };

/** Heures écoulées depuis un instant ISO. */
export function heuresDepuis(iso) {
    if (!iso) return null;
    const instant = new Date(iso).getTime();
    return Number.isNaN(instant) ? null : Math.max(0, (Date.now() - instant) / 3600000);
}

/** « à l'instant », « il y a 3 h », « il y a 12 j ». */
export function ilYa(t, heures) {
    if (heures === null || heures === undefined) return '';
    if (heures < 1) return t('aTraiter.alInstant');
    if (heures < 24) return t('aTraiter.ilYaHeures', { count: Math.round(heures) });
    return t('aTraiter.ilYaJours', { count: Math.round(heures / 24) });
}

/** Durée courte : « 5 h » en dessous de deux jours, « 12 j » au-delà. */
export function duree(t, heures) {
    if (heures < 48) return t('aTraiter.dureeHeures', { count: Math.max(1, Math.round(heures)) });
    return t('aTraiter.dureeJours', { count: Math.round(heures / 24) });
}

/**
 * Jours entre aujourd'hui et une date AAAA-MM-JJ : négatif si elle est
 * passée. Au jour près, sans décalage de fuseau.
 */
export function joursAvant(iso) {
    if (!iso) return null;
    const [a, m, j] = String(iso).slice(0, 10).split('-').map(Number);
    if (!a || !m || !j) return null;
    const maintenant = new Date();
    return Math.round((Date.UTC(a, m - 1, j) - Date.UTC(maintenant.getFullYear(), maintenant.getMonth(), maintenant.getDate())) / 86400000);
}

/** Le titre court d'un élément, quelle que soit sa famille. */
export function titreElement(e) {
    if (!e) return '';
    return e.titre || e.objet || e.nom || e.emetteur || '';
}

/** Initiales d'un nom, pour les pastilles de personnes. */
export function initiales(nom) {
    return String(nom || '')
        .replace(/[^\p{L}. -]/gu, '')
        .split(/[ .-]+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((m) => m[0].toUpperCase())
        .join('');
}

/** Où ouvrir un élément dans l'application. */
export function lienElement(e) {
    if (e.famille === 'appels') return `/appels?appel=${e.id}`;
    if (e.famille === 'cheques') return '/cheques';
    return `/view/${e.id}/${String(e.extension || 'pdf').toLowerCase()}`;
}
