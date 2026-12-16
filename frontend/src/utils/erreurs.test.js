import i18n from '../i18n';
import { messageErreur } from './erreurs';

const reponse = (statut, corps) => ({ status: statut, bodyUsed: false, clone: () => ({ json: async () => { if (corps === undefined) throw new Error('vide'); return corps; } }) });

beforeAll(async () => { await i18n.changeLanguage('fr'); });

describe('messageErreur', () => {
    test('le message précis du serveur est gardé tel quel', async () => {
        expect(await messageErreur(reponse(423, { error: 'Ce dossier est verrouillé — déverrouillez-le avant d\'y archiver un document.' })))
            .toBe('Ce dossier est verrouillé — déverrouillez-le avant d\'y archiver un document.');
    });

    test('validation : le premier message du champ refusé', async () => {
        expect(await messageErreur(reponse(422, { message: 'The titre field is required.', errors: { titre: ['Le titre est obligatoire.'] } })))
            .toBe('Le titre est obligatoire.');
    });

    test('sans message du serveur : une phrase selon le code', async () => {
        expect(await messageErreur(reponse(401, {}))).toMatch(/session a expiré/);
        expect(await messageErreur(reponse(403, undefined))).toMatch(/pas le droit/);
        expect(await messageErreur(reponse(413, {}))).toMatch(/trop volumineux/);
        expect(await messageErreur(reponse(429, {}))).toMatch(/Trop de demandes/);
        expect(await messageErreur(reponse(404, {}))).toMatch(/introuvable/i);
    });

    test('une session expirée l\'emporte sur le texte du serveur', async () => {
        expect(await messageErreur(reponse(401, { error: 'Unauthenticated.' }))).toMatch(/session a expiré/);
    });

    test('panne du serveur : le code à donner au support', async () => {
        const message = await messageErreur(reponse(500, { message: 'Le serveur a rencontré un problème.', reference: 'E-3FA9C1' }));
        expect(message).toMatch(/serveur a rencontré un problème/);
        expect(message).toContain('E-3FA9C1');
    });

    test('panne sans code : pas de phrase sur le code', async () => {
        const message = await messageErreur(reponse(500, {}));
        expect(message).toMatch(/Le serveur a rencontré un problème/);
        expect(message).not.toMatch(/code au support/);
    });

    test('un corps déjà lu par l\'appelant est repris', async () => {
        const res = { status: 409, bodyUsed: true, clone: () => { throw new Error('déjà lu'); } };
        expect(await messageErreur(res, { error: 'Déjà archivé sous « Facture 114 ».' })).toBe('Déjà archivé sous « Facture 114 ».');
        expect(await messageErreur(res)).toMatch(/conflit/);
    });

    test('connexion coupée : pas de réponse, ou une erreur réseau', async () => {
        expect(await messageErreur(null)).toMatch(/Connexion impossible/);
        expect(await messageErreur(new TypeError('Failed to fetch'))).toMatch(/Rien n'a été enregistré/);
    });

    test('autre exception : message neutre mais utile', async () => {
        expect(await messageErreur(new Error('boum'))).toMatch(/n'a pas abouti/);
    });
});
