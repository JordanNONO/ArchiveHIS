import React from 'react';
import { LuBell } from 'react-icons/lu';
import { STATUT_LABELS } from '../StatutBadge';
import { nomCategorie, nomType } from '../../utils/libelleLocalise';
import { duree, heuresDepuis, ilYa, joursAvant } from '../../utils/traitement';

/**
 * Les colonnes de chaque famille de la page « À traiter ». `tri` : la clé
 * envoyée au serveur (absente = colonne non triable). `rendu(e)` : la cellule.
 */

function Deux({ titre, sous, etiquette }) {
    return (
        <span className='block min-w-0'>
            <span className='flex items-center gap-2'>
                <span className='block max-w-[360px] truncate text-sm font-semibold text-foreground'>{titre || '—'}</span>
                {etiquette}
            </span>
            {sous && <span className='mt-px block max-w-[360px] truncate text-[12.5px] text-muted-foreground'>{sous}</span>}
        </span>
    );
}

function Muet() {
    return <span className='text-muted-foreground/60'>—</span>;
}

/** « il y a 3 h · ×2 », avec la cloche ambre ; « Jamais relancé » en gris sinon. */
function Relance({ e, t }) {
    if (!e.relances?.length) return <span className='whitespace-nowrap text-[13px] text-muted-foreground/70'>{t('aTraiter.jamaisRelance')}</span>;
    const derniere = e.relances[0];
    const titre = derniere.mode === 'automatique'
        ? t('aTraiter.histRelanceAuto')
        : `${t('aTraiter.histRelanceManuelle')} ${t('aTraiter.histPar', { par: derniere.par || '—' })}`;

    return (
        <span title={titre} className='inline-flex items-center gap-1.5 whitespace-nowrap text-[13px] text-amber-700 dark:text-amber-400'>
            <LuBell size={14} aria-hidden='true' />
            {ilYa(t, heuresDepuis(derniere.le))}
            {e.relances.length > 1 && <span className='text-muted-foreground'>· ×{e.relances.length}</span>}
        </span>
    );
}

function Echeance({ e, t }) {
    const jours = joursAvant(e.echeance);
    if (jours === null) return <Muet />;
    if (jours < 0) return <span className='whitespace-nowrap font-semibold tabular-nums text-red-600 dark:text-red-400'>{t('aTraiter.echeanceDepassee', { count: -jours })}</span>;
    return <span className='whitespace-nowrap tabular-nums'>{jours === 0 ? t('aTraiter.echeanceAujourdhui') : t('aTraiter.echeanceDans', { count: jours })}</span>;
}

function Duree({ heures, rouge, t }) {
    return <span className={`whitespace-nowrap tabular-nums ${rouge ? 'font-semibold text-red-600 dark:text-red-400' : ''}`}>{duree(t, heures)}</span>;
}

function IlYa({ heures, rouge, t }) {
    return <span className={`whitespace-nowrap tabular-nums ${rouge ? 'font-semibold text-red-600 dark:text-red-400' : ''}`}>{ilYa(t, heures)}</span>;
}

export function colonnesDe(famille, t, i18n) {
    const langue = i18n.language;

    if (famille === 'documents') {
        return [
            {
                cle: 'titre', libelle: t('aTraiter.colDocument'), tri: 'titre',
                rendu: (e) => {
                    const sous = [
                        [nomCategorie({ libelle_cat: e.dossier?.nom, libelle_cat_en: e.dossier?.nom_en }, langue), nomType({ libelle: e.type?.nom, libelle_en: e.type?.nom_en }, langue)].filter(Boolean).join(' › '),
                        e.auteur && t('aTraiter.deposePar', { auteur: e.auteur }),
                    ].filter(Boolean).join(' · ');
                    const etiquette = e.courrier && <span className='shrink-0 rounded border border-border px-1.5 py-px text-[10.5px] font-semibold uppercase tracking-wide text-muted-foreground'>{t('aTraiter.tagCourrier')}</span>;
                    return <Deux titre={e.titre} sous={sous} etiquette={etiquette} />;
                },
            },
            { cle: 'service', libelle: t('aTraiter.colAValiderPar'), rendu: (e) => (e.service ? <span className='whitespace-nowrap'>{e.service}</span> : <Muet />) },
            { cle: 'statut', libelle: t('aTraiter.colSituation'), tri: 'statut', rendu: (e) => <span className='whitespace-nowrap'>{t(STATUT_LABELS[e.statut] || e.statut)}</span> },
            { cle: 'h', libelle: t('aTraiter.colDepuis'), tri: 'h', rendu: (e) => <Duree heures={e.heures} rouge={e.en_retard} t={t} /> },
            { cle: 'ech', libelle: t('aTraiter.colEcheance'), tri: 'ech', rendu: (e) => <Echeance e={e} t={t} /> },
            { cle: 'relance', libelle: t('aTraiter.colRelance'), rendu: (e) => <Relance e={e} t={t} /> },
        ];
    }

    if (famille === 'courriers') {
        return [
            {
                cle: 'objet', libelle: t('aTraiter.colCourrier'), tri: 'objet',
                rendu: (e) => <Deux titre={e.objet} sous={[e.reference, e.expediteur && t('aTraiter.deExpediteur', { expediteur: e.expediteur })].filter(Boolean).join(' · ')} />,
            },
            { cle: 'adresse', libelle: t('aTraiter.colAdresse'), tri: 'adresse', rendu: (e) => (e.adresse_a ? <span className='whitespace-nowrap'>{e.adresse_a}</span> : <Muet />) },
            { cle: 'traiter', libelle: t('aTraiter.colATraiterPar'), rendu: () => <span className='whitespace-nowrap'>{t('aTraiter.public_service')}</span> },
            { cle: 'h', libelle: t('aTraiter.colRecu'), tri: 'h', rendu: (e) => <IlYa heures={e.heures} rouge={e.en_retard} t={t} /> },
            { cle: 'ech', libelle: t('aTraiter.colEcheance'), tri: 'ech', rendu: (e) => <Echeance e={e} t={t} /> },
            { cle: 'relance', libelle: t('aTraiter.colRelance'), rendu: (e) => <Relance e={e} t={t} /> },
        ];
    }

    if (famille === 'appels') {
        return [
            {
                cle: 'nom', libelle: t('aTraiter.colAppelant'), tri: 'nom',
                rendu: (e) => <Deux titre={e.nom || t('aTraiter.appelantInconnu')} sous={[e.organisation, e.telephone].filter(Boolean).join(' · ')} />,
            },
            { cle: 'objet', libelle: t('aTraiter.colObjet'), tri: 'objet', rendu: (e) => <span className='block max-w-[300px] truncate'>{e.objet || e.message || '—'}</span> },
            { cle: 'pour', libelle: t('aTraiter.colPour'), rendu: (e) => (e.pour?.length ? <span className='whitespace-nowrap'>{e.pour.join(', ')}</span> : (e.oriente ? <span className='whitespace-nowrap'>{e.oriente}</span> : <Muet />)) },
            { cle: 'h', libelle: t('aTraiter.colRecu'), tri: 'h', rendu: (e) => <IlYa heures={e.heures} rouge={e.en_retard} t={t} /> },
            { cle: 'relance', libelle: t('aTraiter.colRelance'), rendu: (e) => <Relance e={e} t={t} /> },
        ];
    }

    // chèques
    const euros = new Intl.NumberFormat(langue, { style: 'currency', currency: 'EUR' });

    return [
        {
            cle: 'emetteur', libelle: t('aTraiter.colEmetteur'), tri: 'emetteur',
            rendu: (e) => <Deux titre={e.emetteur} sous={[e.numero && t('aTraiter.chequeNumero', { numero: e.numero }), e.banque].filter(Boolean).join(' · ')} />,
        },
        { cle: 'montant', libelle: t('aTraiter.colMontant'), tri: 'montant', rendu: (e) => (e.montant === null || e.montant === undefined ? <Muet /> : <span className='whitespace-nowrap font-semibold tabular-nums'>{euros.format(e.montant)}</span>) },
        { cle: 'bordereau', libelle: t('aTraiter.colBordereau'), rendu: (e) => (e.bordereau ? <span className='whitespace-nowrap'>{e.bordereau}</span> : <Muet />) },
        { cle: 'h', libelle: t('aTraiter.colDepose'), tri: 'h', rendu: (e) => <IlYa heures={e.heures} t={t} /> },
    ];
}
