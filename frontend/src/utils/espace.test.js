import { appliquerEspaceDuLien, chargerEspaces, choisirEspace, decouperNom, effacerAncienChoixPermanent, nomEspace, installerEnTeteEspace, lireEspace, oublierEspace } from './espace';

describe('espaces', () => {
    const fetchOrigine = window.fetch;
    afterEach(() => { window.fetch = fetchOrigine; localStorage.clear(); sessionStorage.clear(); window.history.replaceState(null, '', '/'); });

    test('l\'espace choisi est retenu puis oublié', () => {
        expect(lireEspace()).toBeNull();
        choisirEspace('agdoc');
        expect(lireEspace()).toBe('agdoc');
        oublierEspace();
        expect(lireEspace()).toBeNull();
    });

    test("le choix ne vaut que pour cet onglet : rien n'est gardé dans le navigateur", () => {
        choisirEspace('perstidoc');
        expect(sessionStorage.getItem('espace')).toBe('perstidoc');
        expect(localStorage.getItem('espace')).toBeNull();
    });

    test("un ancien choix permanent est effacé et n'est plus lu", () => {
        localStorage.setItem('espace', 'agdoc');
        expect(lireEspace()).toBeNull();
        effacerAncienChoixPermanent();
        expect(localStorage.getItem('espace')).toBeNull();
    });

    test("le nom affiché suit l'application choisie, HisDocs par défaut", () => {
        expect(nomEspace()).toBe('HisDocs');
        choisirEspace('perstidoc', 'Prestidocs');
        expect(nomEspace()).toBe('Prestidocs');
        sessionStorage.removeItem('espace_nom');
        choisirEspace('agdoc');
        expect(nomEspace()).toBe('AGDocs');
    });

    test('la fin « Doc(s) » du nom est séparée pour être mise en or', () => {
        expect(decouperNom('HisDocs')).toEqual(['His', 'Docs']);
        expect(decouperNom('Prestidocs')).toEqual(['Presti', 'docs']);
        expect(decouperNom('AGDocs')).toEqual(['AG', 'Docs']);
        expect(decouperNom('Autre')).toEqual(['Autre', '']);
    });

    test('chaque appel à l\'API porte l\'espace choisi, pas les autres adresses', async () => {
        const appel = jest.fn().mockResolvedValue({ ok: true });
        window.fetch = appel;
        installerEnTeteEspace();
        choisirEspace('perstidoc');
        await window.fetch(`${window.location.origin}/api/auth`, { method: 'POST', headers: { 'Content-Type': 'application/json' } });
        const enTetes = appel.mock.calls[0][1].headers;
        expect(enTetes.get('X-Espace')).toBe('perstidoc');
        expect(enTetes.get('Content-Type')).toBe('application/json');
        await window.fetch('https://autre-site.com/api/x');
        expect(appel.mock.calls[1][1]).toBeUndefined();
    });

    test('sans espace choisi, aucun en-tête n\'est ajouté (comportement d\'avant)', async () => {
        const appel = jest.fn().mockResolvedValue({ ok: true });
        window.fetch = appel;
        installerEnTeteEspace();
        await window.fetch(`${window.location.origin}/api/auth`, { method: 'POST' });
        expect(appel.mock.calls[0][1]).toEqual({ method: 'POST' });
    });

    test('lien reçu par e-mail : l\'espace du lien est retenu, la session d\'un autre espace est fermée, le paramètre disparaît', () => {
        choisirEspace('his');
        sessionStorage.setItem('token', 'ANCIEN');
        window.history.replaceState(null, '', '/view/12/pdf?espace=agdoc&x=1');
        appliquerEspaceDuLien();
        expect(lireEspace()).toBe('agdoc');
        expect(sessionStorage.getItem('token')).toBeNull();
        expect(window.location.search).toBe('?x=1');
    });

    test('lien du même espace : la session est gardée', () => {
        choisirEspace('agdoc');
        sessionStorage.setItem('token', 'GARDE');
        window.history.replaceState(null, '', '/?espace=agdoc');
        appliquerEspaceDuLien();
        expect(sessionStorage.getItem('token')).toBe('GARDE');
        expect(window.location.search).toBe('');
    });

    test('un nom d\'espace invalide dans le lien est ignoré', () => {
        window.history.replaceState(null, '', '/?espace=../../x');
        appliquerEspaceDuLien();
        expect(lireEspace()).toBeNull();
    });

    test('liste des espaces : null si le serveur ne répond pas', async () => {
        window.fetch = jest.fn().mockRejectedValue(new Error('réseau'));
        expect(await chargerEspaces()).toBeNull();
    });
});
