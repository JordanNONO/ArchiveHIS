import { ouvrirSessionParPortail } from './connexionPortail';

describe('arrivée depuis le portail', () => {
    beforeEach(() => { sessionStorage.clear(); window.history.replaceState(null, '', '/'); global.fetch = jest.fn(); });

    test('sans jeton dans l\'adresse : rien ne se passe, aucun appel', async () => {
        await ouvrirSessionParPortail();
        expect(global.fetch).not.toHaveBeenCalled();
        expect(sessionStorage.getItem('token')).toBeNull();
    });

    test('avec un jeton : échangé contre une session, puis retiré de l\'adresse', async () => {
        window.history.replaceState(null, '', '/#portail=abc.def');
        global.fetch.mockResolvedValue({ ok: true, json: async () => ({ token: 'JWT123' }) });
        await ouvrirSessionParPortail();
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toEqual({ jeton: 'abc.def' });
        expect(sessionStorage.getItem('token')).toBe('JWT123');
        expect(window.location.hash).toBe('');
    });

    test('jeton refusé : pas de session, la connexion habituelle s\'affiche', async () => {
        window.history.replaceState(null, '', '/#portail=abc.def');
        global.fetch.mockResolvedValue({ ok: false, json: async () => ({}) });
        await ouvrirSessionParPortail();
        expect(sessionStorage.getItem('token')).toBeNull();
        expect(window.location.hash).toBe('');
    });

    test('réseau en panne : aucune erreur', async () => {
        window.history.replaceState(null, '', '/#portail=abc.def');
        global.fetch.mockRejectedValue(new Error('réseau'));
        await expect(ouvrirSessionParPortail()).resolves.toBeUndefined();
    });
});
