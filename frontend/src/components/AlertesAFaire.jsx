import React, { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    LuAlertTriangle, LuArrowDown, LuArrowUpRight, LuCornerUpLeft, LuEyeOff, LuUndo2, LuSend, LuPencil, LuSmartphone, LuSignal, LuSearch,
} from 'react-icons/lu';
import { formaterDate, formaterEuros, nomDetenteur, joursDepuis, JOURS_AVANT_ROUGE } from '../utils/telephonie';

/**
 * « Ce qui demande une action » de la vue d'ensemble Téléphonie.
 *
 * Chaque alerte est cliquable et porte les actions qui la règlent : une alerte
 * qu'on lit mais qu'on ne peut pas traiter d'ici obligeait à chercher la bonne
 * ligne du tableau « Qui détient quoi » — demande explicite 2026-12-01. Les
 * actions rouvrent les formulaires déjà existants (restitution, incident,
 * remise, fiche de la ligne) : aucune nouvelle règle de gestion ici, seulement
 * un raccourci vers celles qui existent.
 */

const classeAction = 'inline-flex min-h-[36px] items-center gap-1.5 rounded-lg border border-border bg-card px-3 text-xs font-medium text-primary transition-colors hover:bg-muted';
const classeActionPrincipale = 'inline-flex min-h-[36px] items-center gap-1.5 rounded-lg border border-primary bg-primary px-3 text-xs font-semibold text-white transition-colors hover:bg-primary/90';
const classeActionDiscrete = 'inline-flex min-h-[36px] items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground';
const classeTexteCliquable = 'rounded text-left text-sm leading-relaxed text-foreground hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';

function Ligne({ pastille, children, actions }) {
    return (
        <li className='px-5 py-3.5'>
            <div className='flex flex-wrap items-start gap-3'>
                <span aria-hidden='true' className={`mt-[7px] h-2 w-2 shrink-0 rounded-full ${pastille}`} />
                <div className='min-w-[260px] flex-grow'>{children}</div>
            </div>
            {actions && <div className='mt-2.5 flex flex-wrap items-center gap-2 pl-5'>{actions}</div>}
        </li>
    );
}

function AlerteNonRestituee({ d, peutGerer, peutVoirSortie, actions }) {
    const { t } = useTranslation();
    const jours = joursDepuis(d.sorti_le);
    const enRetard = jours !== null && jours >= JOURS_AVANT_ROUGE;
    const objet = d.appareil ? d.appareil.modele : d.ligne?.numero;
    const decharge = d.remise?.decharge_statut;

    return (
        <Ligne
            pastille={enRetard ? 'bg-red-600' : 'bg-orange-500'}
            actions={(
                <>
                    {peutGerer && (
                        <button type='button' onClick={() => actions.cloturer(d)} className={classeActionPrincipale}>
                            <LuCornerUpLeft size={13} /> {t('telephonie.marquerRestitue')}
                        </button>
                    )}
                    {peutGerer && (
                        <button type='button' onClick={() => actions.declarerPerdu(d)} className={classeAction}>
                            <LuAlertTriangle size={13} /> {t('telephonie.declarerPerdu')}
                        </button>
                    )}
                    <button type='button' onClick={() => actions.voirDetention(d)} className={classeAction}>
                        <LuArrowDown size={13} /> {t('telephonie.voirLaLigne')}
                    </button>
                    {peutVoirSortie && d.sortie_ligne_id && (
                        <button type='button' onClick={() => actions.voirSortie(d)} className={classeAction}>
                            <LuArrowUpRight size={13} /> {t('telephonie.voirSaSortie')}
                        </button>
                    )}
                    {peutGerer && (
                        <button type='button' onClick={() => actions.masquer(d)} className={classeActionDiscrete}>
                            <LuEyeOff size={13} /> {t('telephonie.pasLui')}
                        </button>
                    )}
                </>
            )}
        >
            <div className='flex flex-wrap items-start justify-between gap-2'>
                <button type='button' onClick={() => actions.voirDetention(d)} className={classeTexteCliquable}>
                    <strong className='font-semibold'>{t('telephonie.alerteNonRestitue')}</strong>{' '}
                    <span className='text-muted-foreground'>
                        {t('telephonie.alerteNonRestitueDetail', { nom: nomDetenteur(d), date: formaterDate(d.sorti_le), objet })}
                    </span>
                </button>
                {jours !== null && (
                    <span
                        title={t('telephonie.alerteJoursTitre')}
                        className={`shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums ${enRetard
                            ? 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200'
                            : 'bg-orange-100 text-orange-900 dark:bg-orange-900/40 dark:text-orange-200'}`}
                    >
                        {t('telephonie.alerteJours', { jours })}
                    </span>
                )}
            </div>
            {decharge === 'signee' && <p className='mt-0.5 text-xs text-green-700 dark:text-green-400'>{t('telephonie.alerteDechargeSignee')}</p>}
            {decharge === 'a_signer' && <p className='mt-0.5 text-xs font-medium text-orange-700 dark:text-orange-400'>{t('telephonie.alerteDechargeNonSignee')}</p>}
        </Ligne>
    );
}

function AlerteLigneLibre({ l, peutGerer, actions }) {
    const { t } = useTranslation();

    return (
        <Ligne
            pastille='bg-orange-500'
            actions={(
                <>
                    {peutGerer && (
                        <button type='button' onClick={() => actions.attribuerLigne(l)} className={classeActionPrincipale}>
                            <LuSend size={13} /> {t('telephonie.attribuerLigne')}
                        </button>
                    )}
                    {peutGerer && (
                        <button type='button' onClick={() => actions.modifierLigne(l)} className={classeAction}>
                            <LuPencil size={13} /> {t('telephonie.suspendreResilier')}
                        </button>
                    )}
                    <button type='button' onClick={() => actions.voirLigne(l)} className={classeAction}>
                        <LuSearch size={13} /> {t('telephonie.voirLaLigneSim')}
                    </button>
                </>
            )}
        >
            <button type='button' onClick={() => actions.voirLigne(l)} className={classeTexteCliquable}>
                <strong className='font-semibold'>{t('telephonie.alerteLigneLibre')}</strong>{' '}
                <span className='text-muted-foreground'>
                    {t('telephonie.alerteLigneLibreDetail', { numero: l.numero, depuis: formaterDate(l.libre_depuis), cout: formaterEuros(l.cout_mensuel) })}
                    {l.perdu_depuis_libre > 0 && ` ${t('telephonie.alerteDejaPerdu', { total: formaterEuros(l.perdu_depuis_libre) })}`}
                </span>
            </button>
        </Ligne>
    );
}

function AlerteEngagement({ e, actions }) {
    const { t } = useTranslation();

    return (
        <Ligne
            pastille='bg-orange-500'
            actions={(
                <button type='button' onClick={() => actions.voirEcheance(e)} className={classeAction}>
                    <LuSearch size={13} /> {t('telephonie.voirLesLignes')}
                </button>
            )}
        >
            <button type='button' onClick={() => actions.voirEcheance(e)} className={classeTexteCliquable}>
                <strong className='font-semibold'>{t('telephonie.alerteEngagement', { jours: e.jours_restants })}</strong>{' '}
                <span className='text-muted-foreground'>
                    {t('telephonie.alerteEngagementDetail', { nombre: e.nombre, operateur: e.operateur, date: formaterDate(e.echeance), cout: formaterEuros(e.cout_mensuel_total) })}
                </span>
            </button>
        </Ligne>
    );
}

/** Alertes masquées par « Ce n'est pas lui » : gardées visibles pour pouvoir les rétablir. */
function AlertesMasquees({ ignorees, peutGerer, onRetablir }) {
    const { t } = useTranslation();
    const [ouvert, setOuvert] = useState(false);
    if (!ignorees.length) return null;

    return (
        <div className='border-t border-border px-5 py-3'>
            <button
                type='button'
                onClick={() => setOuvert((o) => !o)}
                aria-expanded={ouvert}
                className='inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground'
            >
                <LuEyeOff size={13} />
                {t('telephonie.alertesMasquees', { count: ignorees.length })}
                <span aria-hidden='true'>·</span>
                {ouvert ? t('telephonie.masquerLaListe') : t('telephonie.afficherLaListe')}
            </button>
            {ouvert && (
                <ul className='mt-2.5 flex flex-col gap-2'>
                    {ignorees.map((d) => (
                        <li key={d.id} className='flex flex-wrap items-center gap-3 rounded-lg bg-muted/40 px-3 py-2 text-xs'>
                            <span className='inline-flex items-center gap-1.5 font-medium text-foreground'>
                                {d.appareil ? <LuSmartphone size={13} className='text-muted-foreground' /> : <LuSignal size={13} className='text-muted-foreground' />}
                                {nomDetenteur(d)} — {d.appareil ? d.appareil.modele : d.ligne?.numero}
                            </span>
                            <span className='min-w-[160px] flex-grow text-muted-foreground'>
                                {t('telephonie.masqueePar', { motif: d.alerte_ignoree_motif, date: formaterDate(d.alerte_ignoree_le) })}
                            </span>
                            {peutGerer && (
                                <button type='button' onClick={() => onRetablir(d)} className={classeAction}>
                                    <LuUndo2 size={13} /> {t('telephonie.retablirAlerte')}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function AlertesAFaire({ alertes, nbAlertes, peutGerer, peutVoirSortie, actions }) {
    const { t } = useTranslation();
    const ignorees = alertes.materiel_ignore || [];

    return (
        <section className='overflow-hidden rounded-xl border border-border bg-card'>
            <div className='border-b border-border px-5 py-4'>
                <h2 className='flex items-center gap-2 text-sm font-semibold text-foreground'>
                    <LuAlertTriangle size={16} className={nbAlertes ? 'text-orange-600' : 'text-muted-foreground'} />
                    {t('telephonie.aFaire')}
                </h2>
            </div>
            {nbAlertes === 0 ? (
                <p className='px-4 py-10 text-center text-sm text-muted-foreground'>{t('telephonie.rienAFaire')}</p>
            ) : (
                <ul className='divide-y divide-border/60'>
                    {alertes.materiel_non_restitue.map((d) => (
                        <AlerteNonRestituee key={`m${d.id}`} d={d} peutGerer={peutGerer} peutVoirSortie={peutVoirSortie} actions={actions} />
                    ))}
                    {alertes.lignes_facturees_inutilement.map((l) => (
                        <AlerteLigneLibre key={`l${l.id}`} l={l} peutGerer={peutGerer} actions={actions} />
                    ))}
                    {alertes.engagements_proches.map((e) => (
                        <AlerteEngagement key={`e${e.echeance}`} e={e} actions={actions} />
                    ))}
                </ul>
            )}
            <AlertesMasquees ignorees={ignorees} peutGerer={peutGerer} onRetablir={actions.retablir} />
        </section>
    );
}

export default AlertesAFaire;
