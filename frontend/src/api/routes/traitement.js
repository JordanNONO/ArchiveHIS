import { TRAITEMENT_API, RELANCER_TRAITEMENT_API } from '..';
import { getDocumentsATraiterListe } from './document';

/**
 * Page « À traiter » : documents, courriers, appels et chèques en attente, et
 * la relance de la bonne personne — voir
 * backend/app/Http/Controllers/TraitementController.php.
 */

function avecParametres(url, params = {}) {
    const requete = new URLSearchParams();
    Object.entries(params).forEach(([cle, valeur]) => {
        if (valeur === undefined || valeur === null || valeur === '' || valeur === false) return;
        if (cle === 'filtre' && valeur === 'tous') return;
        if (cle === 'page' && Number(valeur) <= 1) return;
        requete.set(cle, valeur === true ? '1' : String(valeur));
    });
    const suffixe = requete.toString();
    return suffixe ? `${url}?${suffixe}` : url;
}

/** Total et « en retard » par famille, et ce que la personne a le droit de voir et de faire. */
export async function getCompteursTraitement() {
    const { url, ...meta } = TRAITEMENT_API;
    return await fetch(`${url}/compteurs`, { ...meta, credentials: 'include' });
}

/**
 * Une page d'une famille : 'documents' | 'courriers' | 'appels' | 'cheques'.
 * Les documents passent par leur propre route (périmètre du compteur du
 * tableau de bord), les trois autres par /traitement/<famille>.
 */
export async function getListeTraitement(famille, params = {}) {
    if (famille === 'documents') return await getDocumentsATraiterListe(params);
    const { url, ...meta } = TRAITEMENT_API;
    return await fetch(avecParametres(`${url}/${famille}`, params), { ...meta, credentials: 'include' });
}

/** À qui partirait la relance — un groupe par public prévu par la règle. type : 'courrier' | 'appel' | 'document'. */
export async function getDestinatairesTraitement(type, id) {
    const { url, ...meta } = TRAITEMENT_API;
    return await fetch(avecParametres(`${url}/destinataires`, { type, id }), { ...meta, credentials: 'include' });
}

/** publics vide = tous les groupes prévus par la règle (relance groupée). */
export async function relancerTraitement({ type, id, publics, message }) {
    const { url, ...meta } = RELANCER_TRAITEMENT_API;
    return await fetch(url, { ...meta, body: JSON.stringify({ type, id, publics: publics || [], message: message || null }), credentials: 'include' });
}
