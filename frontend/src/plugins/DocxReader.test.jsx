import { assainir } from './DocxReader';

jest.mock('mammoth', () => ({ convertToHtml: jest.fn() }));
jest.mock('react-i18next', () => ({ useTranslation: () => ({ t: (k) => k }) }));

describe('assainir (contenu issu d\'un .docx)', () => {
    test('retire les scripts, les gestionnaires d\'événements et les liens javascript:', () => {
        const html = assainir('<p onclick="x()">Bonjour</p><script>alert(1)</script><a href="javascript:alert(1)">piège</a><iframe src="https://x"></iframe>');
        expect(html).toContain('Bonjour');
        expect(html).not.toMatch(/script|onclick|javascript:|iframe/i);
    });

    test('les liens normaux s\'ouvrent dans un nouvel onglet, sans accès à la page', () => {
        const html = assainir('<a href="https://exemple.fr">lien</a>');
        expect(html).toContain('href="https://exemple.fr"');
        expect(html).toContain('target="_blank"');
        expect(html).toContain('rel="noopener noreferrer"');
    });

    test('garde la mise en forme utile : titres, listes, tableaux, images', () => {
        const html = assainir('<h1>T</h1><ul><li>a</li></ul><table><tr><td>c</td></tr></table><img src="data:image/png;base64,AAAA">');
        expect(html).toMatch(/<h1>T<\/h1>/);
        expect(html).toContain('<li>a</li>');
        expect(html).toContain('<td>c</td>');
        expect(html).toContain('<img');
    });
});
