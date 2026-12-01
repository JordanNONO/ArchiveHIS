import { grouperParPersonne, joursDepuis, cleNomPersonne } from './telephonie';

const detention = (id, nom, objet) => ({
    id,
    personnel: null,
    salarie_nom: nom,
    appareil: objet === 'tel' ? { modele: 'Samsung A13' } : null,
    ligne: objet === 'sim' ? { numero: '07 51 01 78 12' } : null,
    sorti_le: '2026-06-30',
    sortie_ligne_id: 11,
    sortie_mois: '2026-06',
});

describe('regroupement des alertes par personne', () => {
    test('le téléphone et la ligne SIM d\'un même salarié ne font qu\'une alerte, téléphone en premier', () => {
        const groupes = grouperParPersonne([
            detention(2, 'KAMGUIA KAMGAIN WILLIAM', 'sim'),
            detention(1, 'KAMGUIA KAMGAIN WILLIAM', 'tel'),
            detention(3, 'KANGA MICHAEL', 'tel'),
        ]);
        expect(groupes.map((g) => g.items.map((d) => d.id))).toEqual([[1, 2], [3]]);
        expect(groupes[0].sortie_ligne_id).toBe(11);
    });

    test('accents, majuscules et ordre des mots ne séparent pas une même personne', () => {
        const groupes = grouperParPersonne([
            detention(1, 'Élodie Bélinga', 'tel'),
            detention(2, 'BELINGA elodie', 'sim'),
        ]);
        expect(groupes).toHaveLength(1);
    });

    test('deux personnes différentes ne fusionnent pas', () => {
        const groupes = grouperParPersonne([
            detention(1, 'AWASSI Jean', 'tel'),
            detention(2, 'AWASSI Jean-Paul', 'tel'),
        ]);
        expect(groupes).toHaveLength(2);
        expect(cleNomPersonne('AWASSI Jean-Paul')).toBe('AWASSI JEAN PAUL');
    });

    test('liste vide', () => {
        expect(grouperParPersonne([])).toEqual([]);
    });
});

describe('jours depuis la sortie', () => {
    test('au jour près, sans décalage de fuseau', () => {
        expect(joursDepuis('2026-11-15', new Date(2026, 10, 27))).toBe(12);
        expect(joursDepuis('2026-11-15T00:00:00.000000Z', new Date(2026, 10, 15))).toBe(0);
    });

    test('une date absente ou invalide ne casse rien', () => {
        expect(joursDepuis(null)).toBeNull();
        expect(joursDepuis('abc')).toBeNull();
    });
});
