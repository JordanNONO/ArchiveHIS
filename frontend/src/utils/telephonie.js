/** Petits formateurs partagés par la page Téléphonie et ses alertes. */

export function formaterDate(v) {
    return v ? new Date(v).toLocaleDateString('fr-FR') : '—';
}

export function formaterEuros(v) {
    if (v === null || v === undefined || v === '') return '—';
    return `${Number(v).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`;
}

/** Le nom du détenteur, que la fiche du personnel existe encore ou non. */
export function nomDetenteur(detention) {
    if (!detention) return null;
    const p = detention.personnel;
    return p ? `${p.nom} ${p.prenom}`.trim() : (detention.salarie_nom || '—');
}

/**
 * Jours écoulés depuis une date AAAA-MM-JJ (ou ISO), au jour près et sans
 * décalage de fuseau : « parti le 15/11 » ne doit pas devenir le 14 parce que
 * le navigateur est à l'ouest de Greenwich.
 */
export function joursDepuis(valeur, aujourdhui = new Date()) {
    if (!valeur) return null;
    const [a, m, j] = String(valeur).slice(0, 10).split('-').map(Number);
    if (!a || !m || !j) return null;
    const depart = Date.UTC(a, m - 1, j);
    const maintenant = Date.UTC(aujourdhui.getFullYear(), aujourdhui.getMonth(), aujourdhui.getDate());
    return Math.max(0, Math.round((maintenant - depart) / 86400000));
}

/** Au-delà de cette durée sans restitution, l'alerte passe du orange au rouge. */
export const JOURS_AVANT_ROUGE = 15;

/** Nom comparable : sans accents, sans ponctuation, mots triés — « MARTIN Sophie » = « Sophie martin ». */
export function cleNomPersonne(nom) {
    return String(nom || '')
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .toUpperCase().replace(/[^A-Z ]/g, ' ')
        .split(' ').filter(Boolean).sort().join(' ');
}

/**
 * Regroupe des détentions par personne : le téléphone et la ligne SIM d'un
 * même salarié parti ne font qu'une alerte. Le téléphone passe avant la ligne.
 * Renvoie [{ cle, nom, sorti_le, sortie_ligne_id, sortie_mois, items }].
 */
export function grouperParPersonne(detentions) {
    const groupes = new Map();
    for (const d of detentions) {
        const cle = cleNomPersonne(nomDetenteur(d)) || `#${d.id}`;
        if (!groupes.has(cle)) {
            groupes.set(cle, {
                cle, nom: nomDetenteur(d), sorti_le: d.sorti_le, sortie_ligne_id: d.sortie_ligne_id, sortie_mois: d.sortie_mois, items: [],
            });
        }
        groupes.get(cle).items.push(d);
    }
    for (const g of groupes.values()) g.items.sort((a, b) => (a.appareil ? 0 : 1) - (b.appareil ? 0 : 1));

    return [...groupes.values()];
}
