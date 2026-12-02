import React from 'react';
import { useTranslation } from 'react-i18next';
import { GROUPES_PARTIES, MODELES_ACCES, PARTIES, niveauParDefaut } from '../utils/acces';

/**
 * « Accès » d'un compte : complet (comme aujourd'hui) ou limité à certaines
 * parties de l'application, chacune en consultation ou en gestion. Servi par
 * la création d'un utilisateur (PersonnelModal) et sa modification
 * (Personnel.jsx).
 *
 * `valeur` : { limite: bool, modules: { partie: 'consulter' | 'gerer' } }.
 * Les parties et leurs niveaux possibles sont dans utils/acces.js (miroir de
 * config/acces_modules.php) ; le serveur valide et fait respecter le tout.
 */
function AccesParPartie({ valeur, onChange }) {
    const { t } = useTranslation();
    const { limite, modules } = valeur;
    const choisies = PARTIES.filter((p) => modules[p.id]);

    function cocher(partie, coche) {
        const suivant = { ...modules };
        if (coche) suivant[partie.id] = niveauParDefaut(partie.id); else delete suivant[partie.id];
        onChange({ limite, modules: suivant });
    }
    function niveau(partie, n) {
        onChange({ limite, modules: { ...modules, [partie.id]: n } });
    }
    function appliquerModele(m) {
        onChange({ limite: true, modules: { ...m.parties } });
    }

    const classeMode = (actif) => `h-9 rounded-lg px-3.5 text-sm transition-colors ${actif ? 'bg-card font-semibold text-foreground shadow-sm' : 'font-medium text-muted-foreground hover:text-foreground'}`;

    return (
        <fieldset className='flex flex-col gap-2.5'>
            <legend className='mb-1 text-sm font-medium'>{t('acces.titre')}</legend>

            <div role='group' aria-label={t('acces.titre')} className='inline-flex w-fit gap-0.5 rounded-xl bg-muted p-[3px]'>
                <button type='button' aria-pressed={!limite} onClick={() => onChange({ limite: false, modules })} className={classeMode(!limite)}>{t('acces.complet')}</button>
                <button type='button' aria-pressed={limite} onClick={() => onChange({ limite: true, modules })} className={classeMode(limite)}>{t('acces.limite')}</button>
            </div>
            <p className='text-xs text-muted-foreground'>{limite ? t('acces.aideLimite') : t('acces.aideComplet')}</p>

            {limite && (
                <div className='flex flex-col gap-3'>
                    <div className='flex flex-wrap items-center gap-2'>
                        <span className='text-xs text-muted-foreground'>{t('acces.modeles')}</span>
                        {MODELES_ACCES.map((m) => (
                            <button
                                key={m.id}
                                type='button'
                                onClick={() => appliquerModele(m)}
                                className='h-8 rounded-full border border-border bg-card px-3 text-xs font-medium transition-colors hover:bg-muted'
                            >
                                {t(`acces.modele_${m.id}`)}
                            </button>
                        ))}
                    </div>

                    {GROUPES_PARTIES.map((g) => (
                        <div key={g}>
                            <p className='mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-muted-foreground'>{t(`acces.groupe_${g}`)}</p>
                            <div className='flex flex-col gap-1.5'>
                                {PARTIES.filter((p) => p.groupe === g).map((p) => {
                                    const actif = !!modules[p.id];
                                    return (
                                        <div
                                            key={p.id}
                                            className={`grid grid-cols-[20px_minmax(0,1fr)_auto] items-center gap-3 rounded-lg border px-3 py-2 transition-colors ${actif ? 'border-primary/30 bg-primary/5' : 'border-border'}`}
                                        >
                                            <input
                                                type='checkbox'
                                                className='checkbox checkbox-sm checkbox-primary'
                                                checked={actif}
                                                onChange={(e) => cocher(p, e.target.checked)}
                                                aria-label={t(`acces.partie_${p.id}`)}
                                            />
                                            <div className='min-w-0'>
                                                <p className='text-sm font-medium'>{t(`acces.partie_${p.id}`)}</p>
                                                <p className='text-xs text-muted-foreground'>{t(`acces.partieAide_${p.id}`)}</p>
                                            </div>
                                            {p.niveaux.length === 1 ? (
                                                <span className='rounded-lg border border-dashed border-border px-2.5 py-1 text-xs text-muted-foreground'>{t(`acces.niveau_${p.niveaux[0]}`)}</span>
                                            ) : (
                                                <span role='group' aria-label={t(`acces.partie_${p.id}`)} className='inline-flex overflow-hidden rounded-lg border border-border bg-card'>
                                                    {p.niveaux.map((n) => (
                                                        <button
                                                            key={n}
                                                            type='button'
                                                            disabled={!actif}
                                                            aria-pressed={modules[p.id] === n}
                                                            onClick={() => niveau(p, n)}
                                                            className={`h-8 px-3 text-xs transition-colors disabled:opacity-40 ${modules[p.id] === n ? 'bg-primary font-semibold text-white' : 'text-muted-foreground hover:bg-muted'}`}
                                                        >
                                                            {t(`acces.niveau_${n}`)}
                                                        </button>
                                                    ))}
                                                </span>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    ))}

                    <p className='text-xs text-muted-foreground'>{t('acces.toujours')}</p>
                    <p role='status' className={`text-xs ${choisies.length ? 'font-medium text-foreground' : 'text-amber-700 dark:text-amber-400'}`}>
                        {choisies.length
                            ? t('acces.resume', { liste: choisies.map((p) => `${t(`acces.partie_${p.id}`)} (${t(`acces.niveau_${modules[p.id]}`).toLowerCase()})`).join(', ') })
                            : t('acces.resumeVide')}
                    </p>
                </div>
            )}
        </fieldset>
    );
}

export default AccesParPartie;
