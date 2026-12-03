import { SERVER_URL } from '../api';

/**
 * Les espaces (HisDocs, Perstidoc, AG Doc) : trois applications complètes sur le
 * même site, avec chacune ses comptes et ses documents.
 *
 * L'espace choisi n'est retenu que dans CET onglet (sessionStorage) : chaque
 * nouvel onglet, et chaque retour après une déconnexion, repasse par l'écran de
 * choix des trois espaces. Il est envoyé au serveur avec chaque appel (en-tête X-Espace) tant qu'on n'est pas
 * connecté ; une fois connecté, c'est le jeton de connexion qui le porte et qui
 * ne peut plus être modifié depuis le navigateur.
 */

const CLE = 'espace';
const CLE_NOM = 'espace_nom';

/** Noms connus, pour un espace ouvert par un lien (?espace=) sans passer par l'écran de choix. */
const NOMS = { his: 'HisDocs', perstidoc: 'Prestidocs', agdoc: 'AGDocs' };

export function lireEspace() {
    try { return window.sessionStorage.getItem(CLE) || null; } catch { return null; }
}

export function choisirEspace(code, nom) {
    try {
        window.sessionStorage.setItem(CLE, code);
        if (nom) window.sessionStorage.setItem(CLE_NOM, nom); else window.sessionStorage.removeItem(CLE_NOM);
    } catch { /* stockage bloqué : le choix sera à refaire */ }
}

export function oublierEspace() {
    try { window.sessionStorage.removeItem(CLE); window.sessionStorage.removeItem(CLE_NOM); } catch { /* sans importance */ }
}

/**
 * Le nom de l'application ouverte (HisDocs, Perstidoc, AG Doc), affiché sur la
 * connexion, l'écran de démarrage et le tour de bienvenue. HisDocs par défaut.
 */
export function nomEspace() {
    let nom = null;
    let code = null;
    try { nom = window.sessionStorage.getItem(CLE_NOM); code = window.sessionStorage.getItem(CLE); } catch { /* rien */ }
    return nom || NOMS[code] || NOMS.his;
}

/** « HisDocs » → ['His', 'Docs'] : la fin « Doc(s) » est en or, comme le logo d'origine. */
export function decouperNom(nom) {
    const m = /^(.*?)(docs?)$/i.exec(nom || '');
    return m && m[1] ? [m[1], m[2]] : [nom || '', ''];
}

/**
 * Avant, le choix était gardé pour toujours dans le navigateur (localStorage), ce
 * qui sautait l'écran de choix dans tout nouvel onglet. On efface cet ancien
 * choix pour que l'écran réapparaisse. À appeler au chargement.
 */
export function effacerAncienChoixPermanent() {
    try { window.localStorage.removeItem(CLE); } catch { /* sans importance */ }
}

/** Ajoute l'espace choisi à chaque appel vers l'API de ce site. */
export function installerEnTeteEspace() {
    if (typeof window.fetch !== 'function' || window.fetch.__espace) return;
    const origine = window.fetch.bind(window);
    const prefixe = `${SERVER_URL}/api`;
    const enveloppe = (entree, init) => {
        const url = typeof entree === 'string' ? entree : (entree && entree.url) || '';
        const code = lireEspace();
        if (code && url.startsWith(prefixe)) {
            const enTetes = new Headers(init?.headers || (typeof entree !== 'string' && entree?.headers) || undefined);
            if (!enTetes.has('X-Espace')) enTetes.set('X-Espace', code);
            return origine(entree, { ...(init || {}), headers: enTetes });
        }
        return origine(entree, init);
    };
    enveloppe.__espace = true;
    window.fetch = enveloppe;
}

/**
 * Lien reçu par e-mail ou notification : « ?espace=perstidoc ». Si l'espace du
 * lien n'est pas celui de la session, on repart d'une connexion dans le bon
 * espace plutôt que d'ouvrir un document introuvable. À appeler avant l'affichage.
 */
export function appliquerEspaceDuLien() {
    let code = null;
    try { code = new URLSearchParams(window.location.search).get('espace'); } catch { return; }
    if (!code || !/^[a-z0-9_-]{1,40}$/.test(code)) return;
    if (code !== lireEspace()) {
        // Session d'un autre espace : on la ferme AVANT de retenir l'espace du lien.
        try { window.sessionStorage.clear(); } catch { /* sans importance */ }
        choisirEspace(code);
    }
    try {
        const adresse = new URL(window.location.href);
        adresse.searchParams.delete('espace');
        window.history.replaceState(null, '', adresse.pathname + adresse.search + adresse.hash);
    } catch { /* sans importance */ }
}

/** Les espaces proposés ; null si le serveur ne répond pas (ancienne version, hors ligne). */
export async function chargerEspaces() {
    try {
        const res = await fetch(`${SERVER_URL}/api/espaces`, { headers: { Accept: 'application/json' } });
        if (!res.ok) return null;
        const { espaces } = await res.json();
        return Array.isArray(espaces) ? espaces : null;
    } catch {
        return null;
    }
}

/** Le Super Administrateur change d'espace sans se reconnecter. */
export async function changerEspaceConnecte(code) {
    const res = await fetch(`${SERVER_URL}/api/auth/espace`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${sessionStorage.getItem('token')}` },
        body: JSON.stringify({ espace: code }),
    });
    if (!res.ok) throw new Error(String(res.status));
    const { token, espace } = await res.json();
    // Les données en mémoire (compteurs, listes) appartiennent à l'ancien espace : on repart proprement,
    // en ne gardant que le nouveau jeton et le nouvel espace.
    sessionStorage.clear();
    sessionStorage.setItem('token', token);
    choisirEspace(code, espace?.nom);
    window.location.assign('/');
}
