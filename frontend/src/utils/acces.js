/**
 * Accès par partie : les parties de l'application qu'un compte à « accès
 * limité » peut ouvrir. Miroir de backend/config/acces_modules.php (le
 * serveur reste seul juge : masquer ici n'est qu'un confort, il refuse de
 * toute façon ce qui n'est pas accordé).
 */

/** Les parties qu'on peut accorder, dans l'ordre du menu. `niveaux` : ce que le serveur accepte. */
export const PARTIES = [
    { id: 'activite', groupe: 'pilotage', niveaux: ['consulter'] },
    { id: 'stats', groupe: 'pilotage', niveaux: ['consulter'] },
    // Aucune permission de simple consultation n'existe pour les appels : un seul niveau.
    { id: 'appels', groupe: 'registres', niveaux: ['gerer'] },
    { id: 'cheques', groupe: 'registres', niveaux: ['consulter', 'gerer'] },
    { id: 'telephonie', groupe: 'registres', niveaux: ['consulter', 'gerer'] },
    { id: 'personnel', groupe: 'rh', niveaux: ['consulter'] },
    { id: 'fluctuation', groupe: 'rh', niveaux: ['consulter', 'gerer'] },
    { id: 'pai', groupe: 'rh', niveaux: ['consulter', 'gerer'] },
    // Les courriers sont des documents : une seule partie « Documents et courriers ».
    { id: 'documents', groupe: 'archives', niveaux: ['consulter', 'gerer'] },
];

export const GROUPES_PARTIES = ['pilotage', 'registres', 'rh', 'archives'];

/** Des accès courants, en un clic. */
export const MODELES_ACCES = [
    { id: 'chequesSeuls', parties: { cheques: 'gerer' } },
    { id: 'appelsSeuls', parties: { appels: 'gerer' } },
    { id: 'documentsLecture', parties: { documents: 'consulter' } },
];

/** Le lien du menu → la partie qui l'ouvre. `null` : jamais pour un compte limité (administration). */
export const PARTIE_DU_LIEN = {
    tableau: 'toujours',
    activite: 'activite',
    statistiques: 'stats',
    courriers: 'documents',
    appels: 'appels',
    cheques: 'cheques',
    telephonie: 'telephonie',
    personnel: 'personnel',
    'bulletins-paie': null,
    'fluctuation-rh': 'fluctuation',
    pai: 'pai',
    documents: 'documents',
    corbeille: 'documents',
};

/** L'accès d'un utilisateur tel que /auth/me l'a envoyé : { limite, modules: { partie: niveau } }. */
export function accesDe(user) {
    return { limite: !!user?.acces?.limite, modules: user?.acces?.modules || {} };
}

/** A-t-on cette partie, au moins en consultation ? Toujours vrai pour un compte à accès complet. */
export function aLaPartie(acces, partie) {
    if (!acces?.limite) return true;
    if (partie === 'toujours') return true;
    return !!partie && !!acces.modules[partie];
}

/** Peut-on modifier dans cette partie ? */
export function peutGererPartie(acces, partie) {
    return !acces?.limite || acces.modules?.[partie] === 'gerer';
}

/** La page « À traiter » s'ouvre dès qu'on a l'une des parties qu'elle rassemble. */
export function aUnePartieATraiter(acces) {
    return !acces?.limite || ['documents', 'appels', 'cheques'].some((p) => aLaPartie(acces, p));
}

/**
 * La partie qui ouvre une page de l'application : 'toujours' (profil, aide,
 * tableau de bord), 'atraiter', une partie du catalogue, ou null (fermée aux
 * comptes limités : administration, bulletins de paie...).
 */
export function partieDuChemin(pathname) {
    const chemin = String(pathname || '/').split('?')[0];
    const commence = (p) => chemin === p || chemin.startsWith(`${p}/`);

    if (chemin === '/' || ['/profile', '/raccourcis', '/contact', '/formation'].some(commence)) return 'toujours';
    if (commence('/a-traiter')) return 'atraiter';
    if (commence('/courriers') || commence('/doc') || commence('/folder') || commence('/view') || commence('/corbeille')) return 'documents';
    if (commence('/appels')) return 'appels';
    if (commence('/cheques')) return 'cheques';
    if (commence('/telephonie')) return 'telephonie';
    if (commence('/personnel')) return 'personnel';
    if (commence('/fluctuation-rh')) return 'fluctuation';
    if (commence('/pai')) return 'pai';
    if (commence('/activite')) return 'activite';
    if (commence('/statistiques')) return 'stats';

    return null;
}

/** Cette page est-elle ouverte à ce compte ? */
export function cheminAutorise(acces, pathname) {
    if (!acces?.limite) return true;
    const partie = partieDuChemin(pathname);
    if (partie === 'toujours') return true;
    if (partie === 'atraiter') return aUnePartieATraiter(acces);

    return aLaPartie(acces, partie);
}

/** {partie: niveau} → [{module, niveau}] : ce qu'attend le serveur. */
export function modulesVersPayload(modules) {
    return Object.entries(modules || {}).map(([module, niveau]) => ({ module, niveau }));
}

/** [{module, niveau}] (liste du personnel) → {partie: niveau}. */
export function payloadVersModules(liste) {
    return Object.fromEntries((liste || []).map((m) => [m.module, m.niveau]));
}

/** Niveau proposé quand on coche une partie : la consultation si elle existe, sinon le seul niveau possible. */
export function niveauParDefaut(partieId) {
    const p = PARTIES.find((x) => x.id === partieId);
    return p?.niveaux.includes('consulter') ? 'consulter' : (p?.niveaux[0] || 'consulter');
}
