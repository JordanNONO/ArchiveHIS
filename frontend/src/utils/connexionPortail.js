import { SERVER_URL } from '../api';

/**
 * Arrivée depuis le portail d'un Super Administrateur (voir public/portail.html
 * et PortailController) : l'adresse porte un jeton à usage unique dans « #portail=… ».
 * On l'échange contre une session, puis on le retire de l'adresse.
 *
 * Sans ce jeton dans l'adresse, la fonction ne fait rien : l'application et sa
 * page de connexion restent strictement les mêmes pour tout le monde.
 */
export async function ouvrirSessionParPortail() {
    const m = /^#portail=([A-Za-z0-9_.-]+)$/.exec(window.location.hash || '');
    if (!m) return;
    // Le jeton ne doit pas rester dans l'adresse ni dans l'historique.
    try { window.history.replaceState(null, '', window.location.pathname + window.location.search); } catch { /* sans importance */ }
    try {
        const res = await fetch(`${SERVER_URL}/api/portail/echanger`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ jeton: m[1] }),
        });
        if (res.ok) {
            const { token } = await res.json();
            if (token) sessionStorage.setItem('token', token);
        }
    } catch { /* hors ligne : la page de connexion habituelle s'affiche */ }
}
