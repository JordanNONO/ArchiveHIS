import { marquerOnboardingVu, onboardingDejaVu } from './onboarding';
import { choisirEspace } from './espace';

describe('tour de bienvenue par espace', () => {
    afterEach(() => { localStorage.clear(); sessionStorage.clear(); });

    test('HisDocs garde l\'ancienne clé : ceux qui ont vu le tour ne le revoient pas', () => {
        localStorage.setItem('onboarding_vu_5', '1');
        choisirEspace('his');
        expect(onboardingDejaVu(5)).toBe(true);
    });

    test('le compte n°5 de Perstidoc n\'hérite pas du tour vu par le compte n°5 de HisDocs', () => {
        choisirEspace('his');
        marquerOnboardingVu(5);
        choisirEspace('perstidoc');
        expect(onboardingDejaVu(5)).toBe(false);
        marquerOnboardingVu(5);
        expect(onboardingDejaVu(5)).toBe(true);
        choisirEspace('agdoc');
        expect(onboardingDejaVu(5)).toBe(false);
    });
});
