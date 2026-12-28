import { GET_PAI_API, CREATE_PAI_API, CREATE_PAI_PROTOCOLE_API, UPDATE_PAI_API, UPDATE_PAI_PROTOCOLE_API, PAI_COMPTEURS_API, CLOTURER_PAI_API, REOUVRIR_PAI_API, CREATE_PAI_OBJECTIF_API, TOGGLE_PAI_OBJECTIF_API, DELETE_PAI_OBJECTIF_API, UPDATE_PAI_OBJECTIF_API, GET_HISSAP_PAI_API, IMPORTER_HISSAP_PAI_API, RESYNCHRONISER_PAI_API } from "..";

/** PAI publiés dans HisSAP, lus en direct, avec leur état ici — voir HissapPaiController. */
export async function getHissapPai() {
    const { url, ...meta } = GET_HISSAP_PAI_API;
    return await fetch(url, { ...meta, credentials: 'include' });
}

/** @param {{client_ids:number[], mois_echeance?:number, donnees_sante?:boolean}} data */
export async function importerHissapPai(data) {
    const { url, ...meta } = IMPORTER_HISSAP_PAI_API;
    return await fetch(url, { ...meta, body: JSON.stringify(data), credentials: 'include' });
}

export async function resynchroniserPaiDossier(id) {
    const { url, ...meta } = RESYNCHRONISER_PAI_API;
    return await fetch(`${url}/${id}/resynchroniser`, { ...meta, credentials: 'include' });
}

/**
 * Dossiers PAI (Projet d'Accompagnement Individualisé) — voir PaiController.
 * @param {boolean} [cloture] - true pour les dossiers clôturés, sinon les dossiers actifs.
 */
export async function getPaiDossiers(cloture = false) {
    const { url, ...meta } = GET_PAI_API;
    return await fetch(`${url}?cloture=${cloture ? '1' : '0'}`, { ...meta, credentials: 'include' });
}

export async function getPaiDossier(id) {
    const { url, ...meta } = GET_PAI_API;
    return await fetch(`${url}/${id}`, { ...meta, credentials: 'include' });
}

/**
 * @param {{titre:string, personnel_concerne_id?:number, nom_beneficiaire?:string, responsable_secteur_id:number, description?:string, date_ouverture?:string}} data
 */
export async function createPaiDossier(data) {
    const { url, ...meta } = CREATE_PAI_API;
    return await fetch(url, { ...meta, body: JSON.stringify(data), credentials: 'include' });
}

/**
 * @param {{titre:string, personnel_concerne_id?:number, nom_beneficiaire?:string, responsable_secteur_id:number, description?:string}} data
 */
export async function updatePaiDossier(id, data) {
    const { url, ...meta } = UPDATE_PAI_API;
    return await fetch(`${url}/${id}`, { ...meta, body: JSON.stringify(data), credentials: 'include' });
}

/** Crée le dossier ET son protocole en une fois — voir ProtocolePai.jsx, mode "nouveau". */
export async function creerPaiAvecProtocole(responsableSecteurId, protocole) {
    const { url, ...meta } = CREATE_PAI_PROTOCOLE_API;
    return await fetch(url, { ...meta, body: JSON.stringify({ responsable_secteur_id: responsableSecteurId, protocole }), credentials: 'include' });
}

/** @param {object} protocole - structure complète du protocole (voir ProtocolePai.jsx) */
export async function updatePaiProtocole(id, protocole) {
    const { url, ...meta } = UPDATE_PAI_PROTOCOLE_API;
    return await fetch(`${url}/${id}/protocole`, { ...meta, body: JSON.stringify({ protocole }), credentials: 'include' });
}

/** Contenu d'un document joint. Il faut passer par un fetch (jeton dans l'en-tête) : un simple lien ne porterait pas la connexion. */
export async function getDocumentPai(dossierId, documentId) {
    const { url, ...meta } = GET_PAI_API;
    return await fetch(`${url}/${dossierId}/documents/${documentId}`, { ...meta, credentials: 'include' });
}

/** Joint un fichier (PDF, Word ou image, 20 Mo max) au dossier. Multipart : pas de Content-Type, le navigateur pose la frontière. */
export async function ajouterDocumentPai(dossierId, fichier) {
    const { url, headers, ...meta } = GET_PAI_API;
    const formData = new FormData();
    formData.append('document', fichier);
    return await fetch(`${url}/${dossierId}/documents`, { ...meta, method: 'POST', headers: { ...headers, Accept: 'application/json' }, body: formData, credentials: 'include' });
}

export async function supprimerDocumentPai(dossierId, documentId) {
    const { url, ...meta } = GET_PAI_API;
    return await fetch(`${url}/${dossierId}/documents/${documentId}`, { ...meta, method: 'DELETE', credentials: 'include' });
}

/** Compteurs agrégés (dossiers actifs, objectifs en retard) pour la tuile du tableau de bord. */
export async function getPaiCompteurs() {
    const { url, ...meta } = PAI_COMPTEURS_API;
    return await fetch(url, { ...meta, credentials: 'include' });
}

export async function cloturerPaiDossier(id) {
    const { url, ...meta } = CLOTURER_PAI_API;
    return await fetch(`${url}/${id}/cloturer`, { ...meta, credentials: 'include' });
}

export async function reouvrirPaiDossier(id) {
    const { url, ...meta } = REOUVRIR_PAI_API;
    return await fetch(`${url}/${id}/reouvrir`, { ...meta, credentials: 'include' });
}

/** @param {{description:string, echeance:string}} data */
export async function createPaiObjectif(dossierId, data) {
    const { url, ...meta } = CREATE_PAI_OBJECTIF_API;
    return await fetch(`${url}/${dossierId}/objectifs`, { ...meta, body: JSON.stringify(data), credentials: 'include' });
}

export async function togglePaiObjectif(id) {
    const { url, ...meta } = TOGGLE_PAI_OBJECTIF_API;
    return await fetch(`${url}/${id}/toggle`, { ...meta, credentials: 'include' });
}

/** @param {{description:string, echeance:string}} data */
export async function updatePaiObjectif(id, data) {
    const { url, ...meta } = UPDATE_PAI_OBJECTIF_API;
    return await fetch(`${url}/${id}`, { ...meta, body: JSON.stringify(data), credentials: 'include' });
}

export async function deletePaiObjectif(id) {
    const { url, ...meta } = DELETE_PAI_OBJECTIF_API;
    return await fetch(`${url}/${id}`, { ...meta, credentials: 'include' });
}
