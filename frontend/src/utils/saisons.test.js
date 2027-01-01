import { anneeNouvelAn, saisonActive } from './saisons';

describe('anneeNouvelAn', () => {
  it("affiche l'année qui commence, avant comme après minuit", () => {
    expect(anneeNouvelAn(new Date(2026, 11, 30))).toBe(2027);
    expect(anneeNouvelAn(new Date(2026, 11, 31, 23, 59))).toBe(2027);
    expect(anneeNouvelAn(new Date(2027, 0, 1))).toBe(2027);
    expect(anneeNouvelAn(new Date(2027, 0, 2, 18))).toBe(2027);
  });

  it('hors période (aperçu forcé), annonce le prochain Nouvel An', () => {
    expect(anneeNouvelAn(new Date(2027, 0, 3))).toBe(2028);
    expect(anneeNouvelAn(new Date(2027, 5, 15))).toBe(2028);
  });

  it('le décor du Nouvel An est bien actif du 30 décembre au 2 janvier', () => {
    expect(saisonActive(new Date(2026, 11, 30))).toBe('nouvelan');
    expect(saisonActive(new Date(2027, 0, 2))).toBe('nouvelan');
    expect(saisonActive(new Date(2027, 0, 3))).toBeNull();
  });
});
