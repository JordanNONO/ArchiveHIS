import { toast } from 'react-toastify';
import i18n from '../i18n';

/**
 * Le message d'erreur à montrer à la personne, selon la vraie cause — jamais un
 * simple « Une erreur est survenue ».
 *
 * `source` : la réponse du serveur (Response), ou l'erreur attrapée par un
 * `catch` (connexion coupée, etc.), ou rien du tout (`null`/`undefined`, quand
 * l'appel a été avalé par `.catch(() => null)` : la requête n'a pas abouti).
 * `corps` : le JSON déjà lu par l'appelant, si c'est le cas — le corps d'une
 * réponse ne se lit qu'une fois.
 *
 * Le serveur répond le plus souvent avec un message précis et déjà traduit
 * (`error`, ou le premier message d'une validation) : on le garde tel quel. Ce
 * texte-ci ne sert que lorsqu'il n'y en a pas.
 */
export async function messageErreur(source, corps) {
    const t = (cle, options) => i18n.t(`erreurs.${cle}`, options);

    // Pas de réponse : la requête n'a pas abouti.
    if (!source || typeof source.status !== 'number') {
        if (typeof navigator !== 'undefined' && navigator.onLine === false) return t('horsLigne');
        // « Failed to fetch » : réseau coupé, pare-feu, antivirus… rien n'a été enregistré.
        if (!source || source instanceof TypeError) return t('reseau');
        return `${t('inattendue')} ${t('codeTechnique', { code: source.name || 'Error' })}`;
    }

    let donnees = corps;
    if (donnees === undefined) {
        try { donnees = source.bodyUsed ? {} : await source.clone().json(); } catch { donnees = {}; }
    }
    donnees = donnees && typeof donnees === 'object' ? donnees : {};

    const statut = source.status;
    // Message précis du serveur : « error » (messages écrits à la main), sinon la
    // première erreur de validation Laravel. Le « message » seul n'est repris que
    // pour un refus de validation : ailleurs c'est souvent un texte technique.
    const premiereValidation = donnees.errors ? Object.values(donnees.errors).flat()[0] : null;
    const precis = typeof donnees.error === 'string' && donnees.error
        ? donnees.error
        : premiereValidation || (statut === 422 && typeof donnees.message === 'string' ? donnees.message : null);

    if (statut === 401) return t('sessionExpiree');
    if (statut >= 500) {
        const reference = donnees.reference;
        const base = precis || t('serveur');
        return reference ? `${base} ${t('referenceSupport', { reference })}` : base;
    }
    if (precis) return precis;
    if (statut === 403) return t('nonAutorise');
    if (statut === 404) return t('introuvable');
    if (statut === 409) return t('conflit');
    if (statut === 413) return t('tropVolumineux');
    if (statut === 419) return t('sessionExpiree');
    if (statut === 422) return t('invalide');
    if (statut === 423) return t('verrouille');
    if (statut === 429) return t('tropDeDemandes');
    // Code HTTP non prévu (400, 405, 408…) : on le montre, il dit où chercher.
    return `${t('inattendue')} ${t('codeTechnique', { code: statut })}`;
}

/** Affiche le message d'erreur précis dans un toast (voir messageErreur). */
export async function toastErreur(source, corps) {
    const message = await messageErreur(source, corps);
    toast.error(message);
    return message;
}
