import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { LuBell, LuCheck, LuExternalLink, LuX } from 'react-icons/lu';
import { getDestinatairesTraitement } from '../../api/routes/traitement';
import { useFermetureParRetour } from '../../hooks/useFermetureParRetour';
import { STATUT_LABELS } from '../StatutBadge';
import { nomCategorie, nomType } from '../../utils/libelleLocalise';
import { duree, heuresDepuis, ilYa, initiales, joursAvant, titreElement, TYPE_RELANCE } from '../../utils/traitement';

/**
 * Le détail d'un élément, sur le côté : informations, qui doit le traiter,
 * historique des relances — et les actions (relancer, marquer traité,
 * ouvrir). « Retour » le referme au lieu de quitter la page.
 */

function echeanceTexte(e, t) {
    const jours = joursAvant(e.echeance);
    if (jours === null) return t('aTraiter.echeanceAucune');
    if (jours < 0) return t('aTraiter.echeanceDepassee', { count: -jours });
    return jours === 0 ? t('aTraiter.echeanceAujourdhui') : t('aTraiter.echeanceDans', { count: jours });
}

/** Les lignes « libellé : valeur » de chaque famille. */
function infos(e, famille, t, i18n) {
    const langue = i18n.language;
    if (famille === 'documents') {
        return [
            [t('aTraiter.kvDossier'), [nomCategorie({ libelle_cat: e.dossier?.nom, libelle_cat_en: e.dossier?.nom_en }, langue), nomType({ libelle: e.type?.nom, libelle_en: e.type?.nom_en }, langue)].filter(Boolean).join(' › ')],
            [t('aTraiter.kvDeposePar'), e.auteur],
            [t('aTraiter.kvSituation'), t(STATUT_LABELS[e.statut] || e.statut)],
            [t('aTraiter.kvEnAttenteDepuis'), duree(t, e.heures)],
            [t('aTraiter.kvEcheance'), echeanceTexte(e, t)],
            [t('aTraiter.kvService'), e.service],
        ];
    }
    if (famille === 'courriers') {
        return [
            [t('aTraiter.kvReference'), e.reference],
            [t('aTraiter.kvExpediteur'), e.expediteur],
            [t('aTraiter.kvAdresseA'), e.adresse_a],
            [t('aTraiter.kvEnregistrePar'), e.auteur],
            [t('aTraiter.kvRecu'), ilYa(t, e.heures)],
            [t('aTraiter.kvEcheance'), echeanceTexte(e, t)],
        ];
    }
    if (famille === 'appels') {
        return [
            [t('aTraiter.kvAppelant'), [e.nom, e.organisation].filter(Boolean).join(', ')],
            [t('aTraiter.kvTelephone'), e.telephone],
            [t('aTraiter.kvMessage'), e.message || e.objet],
            [t('aTraiter.kvPour'), e.pour?.join(', ')],
            [t('aTraiter.kvOriente'), e.oriente],
            [t('aTraiter.kvPrisPar'), e.auteur],
            [t('aTraiter.kvRecu'), ilYa(t, e.heures)],
        ];
    }
    const euros = new Intl.NumberFormat(langue, { style: 'currency', currency: 'EUR' });
    return [
        [t('aTraiter.kvEmetteur'), e.emetteur],
        [t('aTraiter.kvBeneficiaire'), e.beneficiaire],
        [t('aTraiter.kvMontant'), e.montant === null || e.montant === undefined ? null : euros.format(e.montant)],
        [t('aTraiter.kvNumero'), e.numero],
        [t('aTraiter.kvBanque'), e.banque],
        [t('aTraiter.kvBordereau'), e.bordereau],
        [t('aTraiter.kvEnregistrePar'), e.auteur],
        [t('aTraiter.kvDepose'), ilYa(t, e.heures)],
    ];
}

function VoletTraitement({ element, famille, droits, onFermer, onRelancer, onTraiter, onOuvrir }) {
    const { t, i18n } = useTranslation();
    const fenetreRef = useRef(null);
    useFermetureParRetour(fenetreRef, onFermer);

    const [groupes, setGroupes] = useState(null);
    const type = TYPE_RELANCE[famille];

    // Qui doit traiter (un groupe par public de la règle) — pas pour les chèques.
    useEffect(() => {
        setGroupes(null);
        if (!type) return undefined;
        let annule = false;
        getDestinatairesTraitement(type, element.id)
            .then(async (res) => { const corps = await res.json().catch(() => ({})); if (!annule) setGroupes(res.ok ? (corps.groupes || []) : []); })
            .catch(() => { if (!annule) setGroupes([]); });
        return () => { annule = true; };
    }, [type, element.id]);

    useEffect(() => {
        const surTouche = (e) => { if (e.key === 'Escape') onFermer(); };
        document.addEventListener('keydown', surTouche);
        return () => document.removeEventListener('keydown', surTouche);
    }, [onFermer]);

    useEffect(() => { fenetreRef.current?.querySelector('[data-fermer]')?.focus(); }, [element.id]);

    const peutRelancer = !!type && !!droits?.relancer?.[famille];
    const peutTraiter = (famille === 'appels' || famille === 'cheques') && !!droits?.traiter?.[famille];
    const lignes = infos(element, famille, t, i18n).filter(([, valeur]) => valeur !== null && valeur !== undefined && valeur !== '');
    const evenementRecu = {
        documents: 'aTraiter.histRecuDocument', courriers: 'aTraiter.histRecuCourrier', appels: 'aTraiter.histRecuAppel', cheques: 'aTraiter.histRecuCheque',
    }[famille];

    return createPortal(
        <>
            <div className='fixed inset-0 z-[80] bg-black/35' onClick={onFermer} aria-hidden='true' />
            <aside
                ref={fenetreRef}
                data-fenetre-historique=''
                role='dialog'
                aria-modal='true'
                aria-label={titreElement(element)}
                className='fixed bottom-0 right-0 top-0 z-[85] flex w-[440px] max-w-full flex-col border-l border-border bg-card shadow-2xl max-sm:top-auto max-sm:max-h-[88vh] max-sm:rounded-t-2xl max-sm:border-l-0 max-sm:border-t'
            >
                <header className='flex items-start gap-3 border-b border-border px-5 pb-3.5 pt-[18px]'>
                    <div className='min-w-0 flex-1'>
                        <p className='text-[11.5px] font-semibold uppercase tracking-wider text-muted-foreground'>
                            {t(`aTraiter.famille_${famille}_singulier`)}
                            {element.en_retard && <span className='text-red-600 dark:text-red-400'> · {t('aTraiter.tagRetard')}</span>}
                        </p>
                        <h2 className='mt-0.5 text-[17px] font-semibold leading-snug text-foreground'>{titreElement(element)}</h2>
                    </div>
                    <button type='button' data-fermer='' onClick={onFermer} aria-label={t('commun.fermer')} className='flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border text-muted-foreground transition-colors hover:bg-muted hover:text-foreground'>
                        <LuX size={17} />
                    </button>
                </header>

                <div className='flex-1 overflow-y-auto px-5 pb-5'>
                    <h3 className='mb-2 mt-5 text-[11.5px] font-semibold uppercase tracking-wider text-muted-foreground'>{t('aTraiter.voletInformations')}</h3>
                    <dl className='grid grid-cols-[120px_minmax(0,1fr)] gap-x-3 gap-y-2 text-sm'>
                        {lignes.map(([libelle, valeur]) => (
                            <React.Fragment key={libelle}>
                                <dt className='text-muted-foreground'>{libelle}</dt>
                                <dd className='min-w-0 break-words text-foreground'>{valeur}</dd>
                            </React.Fragment>
                        ))}
                    </dl>

                    {type && (
                        <>
                            <h3 className='mb-2 mt-6 text-[11.5px] font-semibold uppercase tracking-wider text-muted-foreground'>{t('aTraiter.voletQuiTraite')}</h3>
                            {groupes === null ? (
                                <p className='text-[13px] text-muted-foreground'>{t('aTraiter.chargementDestinataires')}</p>
                            ) : groupes.length === 0 ? (
                                <p className='text-[13px] text-muted-foreground'>{t('aTraiter.aucunDestinataire')}</p>
                            ) : (
                                <ul className='flex flex-col gap-2.5'>
                                    {groupes.map((g) => (
                                        <li key={g.public} className='flex items-center gap-2.5 text-sm'>
                                            <span className='flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary/10 text-[11px] font-bold text-primary' aria-hidden='true'>{g.nombre > 1 ? '··' : initiales(g.noms?.[0])}</span>
                                            <span className='min-w-0 flex-1'>
                                                <span className='block font-medium text-foreground'>{t(`aTraiter.public_${g.public}`)}</span>
                                                <span className='block truncate text-[12.5px] text-muted-foreground'>{t('aTraiter.groupeNombre', { count: g.nombre })}{g.noms?.length ? ` · ${g.noms.join(', ')}` : ''}</span>
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </>
                    )}

                    <h3 className='mb-2 mt-6 text-[11.5px] font-semibold uppercase tracking-wider text-muted-foreground'>{t('aTraiter.voletHistorique')}</h3>
                    <ol className='flex flex-col'>
                        {(element.relances || []).map((r, i) => (
                            <li key={`${r.le}-${i}`} className='relative pb-3.5 pl-5 text-sm'>
                                <span aria-hidden='true' className='absolute left-0 top-[7px] h-2 w-2 rounded-full bg-amber-500' />
                                <span aria-hidden='true' className='absolute bottom-0 left-[3px] top-[17px] w-px bg-border' />
                                <span className='block font-medium text-foreground'>{r.mode === 'automatique' ? t('aTraiter.histRelanceAuto') : t('aTraiter.histRelanceManuelle')}</span>
                                <span className='block text-[12.5px] text-muted-foreground'>
                                    {ilYa(t, heuresDepuis(r.le))}{r.mode === 'manuelle' && r.par ? ` · ${t('aTraiter.histPar', { par: r.par })}` : ''}
                                </span>
                                {r.message && <span className='mt-1 block rounded-lg bg-muted/50 px-2.5 py-1.5 text-[13px] text-foreground'>{r.message}</span>}
                            </li>
                        ))}
                        <li className='relative pl-5 text-sm'>
                            <span aria-hidden='true' className='absolute left-0 top-[7px] h-2 w-2 rounded-full bg-muted-foreground/50' />
                            <span className='block font-medium text-foreground'>{t(evenementRecu)}</span>
                            <span className='block text-[12.5px] text-muted-foreground'>{ilYa(t, element.heures)}</span>
                        </li>
                    </ol>
                </div>

                <footer className='flex gap-2 border-t border-border px-5 py-3.5'>
                    {peutRelancer && (
                        <button type='button' onClick={(ev) => onRelancer([element], ev.currentTarget)} className='inline-flex h-10 flex-1 items-center justify-center gap-1.5 rounded-lg bg-primary px-3.5 text-sm font-semibold text-white transition-colors hover:bg-primary/90'>
                            <LuBell size={15} aria-hidden='true' /> {t('aTraiter.relancer')}
                        </button>
                    )}
                    {peutTraiter && (
                        <button type='button' onClick={() => onTraiter(element)} className={`inline-flex h-10 items-center justify-center gap-1.5 rounded-lg px-3.5 text-sm font-semibold transition-colors ${peutRelancer ? 'border border-border bg-card text-foreground hover:bg-muted' : 'flex-1 bg-primary text-white hover:bg-primary/90'}`}>
                            <LuCheck size={15} aria-hidden='true' /> {t('aTraiter.marquerTraite')}
                        </button>
                    )}
                    <button type='button' onClick={() => onOuvrir(element)} className={`inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border bg-card px-3.5 text-sm font-medium text-foreground transition-colors hover:bg-muted ${!peutRelancer && !peutTraiter ? 'flex-1' : ''}`}>
                        <LuExternalLink size={15} aria-hidden='true' /> {t('aTraiter.ouvrir')}
                    </button>
                </footer>
            </aside>
        </>,
        document.body,
    );
}

export default VoletTraitement;
