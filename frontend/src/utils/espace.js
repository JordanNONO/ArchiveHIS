import { SERVER_URL } from '../api';

/**
 * Les espaces (HisDocs, Perstidoc, AG Doc) : trois applications complètes sur le
 * même site, avec chacune ses comptes et ses documents.
 *
 * L'espace choisi à l'ouverture du site est retenu dans ce navigateur. Il est
 * envoyé au serveur avec chaque appel (en-tête X-Espace) tant qu'on n'est pas
 * connecté ; une fois connecté, c'est le jeton de connexion qui le porte et qui
 * ne peut plus être modifié depuis le navigateur.
 */

const CLE = 'espace';

export function lireEspace() {
    try { return window.localStorage.getItem(CLE) || null; } catch { return null; }
}

export function choisirEspace(code) {
    try { window.localStorage.setItem(CLE, code); } catch { /* navigation privée : le choix sera à refaire */ }
}

export function oublierEspace() {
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
        choisirEspace(code);
        try { window.sessionStorage.clear(); } catch { /* sans importance */ }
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
    const { token } = await res.json();
    choisirEspace(code);
    sessionStorage.setItem('token', token);
    // Les données en mémoire (compteurs, listes) appartiennent à l'ancien espace : on repart proprement.
    const garde = sessionStorage.getItem('token');
    sessionStorage.clear();
    sessionStorage.setItem('token', garde);
    window.location.assign('/');
}
