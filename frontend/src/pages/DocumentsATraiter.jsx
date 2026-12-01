import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { LuSearch, LuCheckCircle2, LuRefreshCw } from 'react-icons/lu';
import MenuDeroulant from '../components/MenuDeroulant';
import Pagination from '../components/Pagination';
import { STATUT_LABELS } from '../components/StatutBadge';
import { getDocumentsATraiterListe } from '../api/routes/document';
import { avecParamsGlobaux, remplacementSilencieux } from '../utils/paramsUrl';
import { nomCategorie, nomType } from '../utils/libelleLocalise';

/**
 * La liste COMPLÈTE derrière « N à traiter » (barre du haut, carte de
 * l'accueil, Mes tâches) — demande explicite 2026-12-01. Le panneau de
 * l'accueil n'en montre que 5 par catégorie : jusque-là, aucun écran ne
 * permettait de parcourir les N documents en attente ou en retard.
 *
 * Même périmètre que le compteur (voir DocumentController::aTraiterListe) :
 * « Tous » retombe donc sur le même nombre. « En retard » recoupe « en
 * attente » : un document attend depuis 7 jours ou plus, ou son délai de
 * traitement est dépassé.
 *
 * Filtre, recherche, dossier, ordre et page vivent dans l'adresse : le bouton
 * « retour » depuis un document ramène à la même liste, au même endroit.
 */

const FILTRES = ['tous', 'retard', 'attente', 'rejetes'];
const ORDRES = ['ancien', 'recent'];

const STYLES_EXTENSION = {
    pdf: 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
    doc: 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300',
    docx: 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300',
    xls: 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
    xlsx: 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
    jpg: 'bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300',
    jpeg: 'bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300',
    png: 'bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300',
};

// Pastille de situation : bleu = en transit, ambre = en cours, rouge = à corriger, gris = fin de vie.
const POINT_STATUT = {
    SOUMIS: 'bg-blue-500',
    TRANSMIS_AU_SERVICE: 'bg-blue-500',
    EN_COURS_DE_TRAITEMENT: 'bg-amber-500',
    INCOMPLET_REJETE: 'bg-red-600',
    EXPIRE_A_PURGER: 'bg-neutral-400',
};

/** Jours écoulés depuis une date AAAA-MM-JJ (au jour près, sans décalage de fuseau). */
function joursDepuisDate(iso) {
    const [a, m, j] = String(iso).slice(0, 10).split('-').map(Number);
    if (!a || !m || !j) return 0;
    const maintenant = new Date();
    return Math.round((Date.UTC(maintenant.getFullYear(), maintenant.getMonth(), maintenant.getDate()) - Date.UTC(a, m - 1, j)) / 86400000);
}

function LigneChargement() {
    return (
        <div className='grid grid-cols-[2.5rem_minmax(0,1fr)] items-center gap-3.5 border-t border-border px-4 py-3 first:border-t-0 animate-pulse'>
            <div className='h-10 w-10 rounded-lg bg-muted' />
            <div className='flex flex-col gap-2'>
                <div className='h-3.5 w-2/3 rounded bg-muted' />
                <div className='h-3 w-1/3 rounded bg-muted' />
            </div>
        </div>
    );
}

function DocumentsATraiter() {
    const { t, i18n } = useTranslation();
    const [searchParams, setSearchParams] = useSearchParams();

    const [filtre, setFiltre] = useState(() => (FILTRES.includes(searchParams.get('filtre')) ? searchParams.get('filtre') : 'tous'));
    const [saisie, setSaisie] = useState(() => searchParams.get('q') || '');
    const [recherche, setRecherche] = useState(() => searchParams.get('q') || '');
    const [dossier, setDossier] = useState(() => searchParams.get('dossier') || '');
    const [tri, setTri] = useState(() => (ORDRES.includes(searchParams.get('tri')) ? searchParams.get('tri') : 'ancien'));
    const [page, setPage] = useState(() => Math.max(1, Number(searchParams.get('page')) || 1));

    const [donnees, setDonnees] = useState(null);
    const [dossiers, setDossiers] = useState([]);
    const [chargement, setChargement] = useState(true);
    const [erreur, setErreur] = useState(false);
    const numeroRequete = useRef(0);
    const listeRef = useRef(null);

    // La frappe n'interroge le serveur qu'une fois la saisie posée.
    useEffect(() => {
        if (saisie === recherche) return undefined;
        const minuteur = setTimeout(() => { setRecherche(saisie); setPage(1); }, 300);
        return () => clearTimeout(minuteur);
    }, [saisie, recherche]);

    useEffect(() => {
        const params = {};
        if (filtre !== 'tous') params.filtre = filtre;
        if (recherche) params.q = recherche;
        if (dossier) params.dossier = dossier;
        if (tri !== 'ancien') params.tri = tri;
        if (page > 1) params.page = String(page);
        setSearchParams(avecParamsGlobaux(params), remplacementSilencieux());
    }, [filtre, recherche, dossier, tri, page, setSearchParams]);

    const charger = useCallback(async () => {
        const numero = ++numeroRequete.current;
        setChargement(true);
        setErreur(false);
        try {
            const res = await getDocumentsATraiterListe({ filtre, q: recherche, dossier, tri, page });
            if (res.status !== 200) throw new Error(String(res.status));
            const corps = await res.json();
            // Une réponse arrivée après une requête plus récente est périmée : on l'ignore.
            if (numero !== numeroRequete.current) return;
            setDonnees(corps);
            setDossiers(corps.dossiers || []);
            // Un filtre qui laisse moins de pages que celle demandée (suppression entre-temps) : on revient à la dernière.
            if (corps.pages > 0 && page > corps.pages) setPage(corps.pages);
        } catch {
            if (numero === numeroRequete.current) setErreur(true);
        } finally {
            if (numero === numeroRequete.current) setChargement(false);
        }
    }, [filtre, recherche, dossier, tri, page]);

    useEffect(() => { charger(); }, [charger]);

    function changerFiltre(valeur) { setFiltre(valeur); setPage(1); }
    function changerDossier(valeur) { setDossier(valeur); setPage(1); }
    function changerOrdre(valeur) { setTri(valeur); setPage(1); }
    function changerPage(valeur) {
        setPage(valeur);
        listeRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    function toutAfficher() {
        setFiltre('tous'); setSaisie(''); setRecherche(''); setDossier(''); setTri('ancien'); setPage(1);
    }

    const compteurs = donnees?.compteurs;
    const filtreActif = filtre !== 'tous' || recherche !== '' || dossier !== '';

    const optionsDossier = [
        { value: '', label: t('aTraiter.tousLesDossiers') },
        ...dossiers.map((d) => ({
            value: String(d.id),
            label: `${nomCategorie({ libelle_cat: d.nom, libelle_cat_en: d.nom_en }, i18n.language)} (${d.total})`,
        })),
    ];

    function delai(d) {
        if (!d.attente) {
            return { texte: d.statut === 'EXPIRE_A_PURGER' ? t('aTraiter.expireDepuis', { count: d.jours }) : t('aTraiter.rejeteIlYA', { count: d.jours }), rouge: false };
        }
        if (d.delai_depasse) return { texte: t('home.delaiDepasseDepuis', { count: joursDepuisDate(d.echeance) }), rouge: true };
        if (d.echeance) {
            const restant = -joursDepuisDate(d.echeance);
            if (restant >= 0 && restant <= 3) return { texte: t('home.aTraiterDans', { count: restant }), rouge: false };
        }
        if (d.jours === 0) return { texte: t('aTraiter.arriveAujourdhui'), rouge: false };
        return { texte: t('home.enAttenteDepuis', { count: d.jours }), rouge: d.en_retard };
    }

    const chips = [
        { cle: 'tous', libelle: t('aTraiter.filtreTous') },
        { cle: 'retard', libelle: t('aTraiter.filtreRetard'), alerte: true },
        { cle: 'attente', libelle: t('aTraiter.filtreAttente') },
        { cle: 'rejetes', libelle: t('aTraiter.filtreRejetes') },
    ];

    return (
        <div className='mx-auto flex w-full max-w-5xl flex-col px-4 pb-10 pt-6 sm:px-6'>

            <header className='flex flex-wrap items-end justify-between gap-4'>
                <div className='min-w-0'>
                    <h1 className='text-xl font-semibold tracking-tight text-foreground'>{t('aTraiter.titre')}</h1>
                    <p className='mt-1 max-w-[62ch] text-sm text-muted-foreground'>{t('aTraiter.sousTitre')}</p>
                </div>
                {compteurs && (
                    <div className='text-right'>
                        <p className='text-4xl font-bold leading-none tracking-tight tabular-nums text-foreground'>{compteurs.tous}</p>
                        <p className='mt-1 text-xs text-muted-foreground'>{t('aTraiter.totalLibelle')}</p>
                    </div>
                )}
            </header>

            <div role='group' aria-label={t('aTraiter.filtrerSituation')} className='mt-5 flex flex-wrap gap-2'>
                {chips.map((c) => (
                    <button
                        key={c.cle}
                        type='button'
                        onClick={() => changerFiltre(c.cle)}
                        aria-pressed={filtre === c.cle}
                        className={`inline-flex min-h-[40px] items-center gap-2 rounded-[10px] border px-3 text-sm font-medium transition-colors ${filtre === c.cle
                            ? 'border-primary bg-primary text-white'
                            : 'border-border bg-card text-foreground hover:bg-muted'}`}
                    >
                        {c.libelle}
                        {compteurs && (
                            <span className={`tabular-nums font-semibold ${filtre === c.cle ? 'text-white/85' : (c.alerte && compteurs[c.cle] > 0 ? 'text-red-600 dark:text-red-400' : 'text-muted-foreground')}`}>
                                {compteurs[c.cle]}
                            </span>
                        )}
                    </button>
                ))}
            </div>

            <div className='mt-3 flex flex-wrap items-center gap-2.5'>
                <label className='relative min-w-0 flex-1 basis-[240px]'>
                    <span className='sr-only'>{t('aTraiter.rechercher')}</span>
                    <LuSearch size={16} aria-hidden='true' className='pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground' />
                    <input
                        type='search'
                        value={saisie}
                        onChange={(e) => setSaisie(e.target.value)}
                        placeholder={t('aTraiter.rechercher')}
                        autoComplete='off'
                        className='h-10 w-full rounded-[10px] border border-border bg-card pl-9 pr-3 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-2 focus:ring-primary/30'
                    />
                </label>
                <MenuDeroulant
                    value={dossier}
                    onChange={changerDossier}
                    options={optionsDossier}
                    className='max-w-full'
                    boutonClassName='h-10 min-w-[200px] max-w-full rounded-[10px] bg-card'
                />
                <div role='group' aria-label={t('aTraiter.ordre')} className='inline-flex overflow-hidden rounded-[10px] border border-border bg-card'>
                    {ORDRES.map((o) => (
                        <button
                            key={o}
                            type='button'
                            onClick={() => changerOrdre(o)}
                            aria-pressed={tri === o}
                            className={`h-10 px-3 text-sm transition-colors ${tri === o ? 'bg-primary/10 font-semibold text-primary' : 'text-muted-foreground hover:bg-muted'}`}
                        >
                            {t(o === 'ancien' ? 'aTraiter.triAncien' : 'aTraiter.triRecent')}
                        </button>
                    ))}
                </div>
            </div>

            <p ref={listeRef} aria-live='polite' className='mt-5 min-h-[20px] scroll-mt-4 px-0.5 text-[13px] text-muted-foreground'>
                {donnees && donnees.total_resultats > 0 && t('aTraiter.resultats', { count: donnees.total_resultats, page: donnees.page, pages: donnees.pages })}
            </p>

            <section className={`mt-2 overflow-hidden rounded-xl border border-border bg-card transition-opacity ${chargement && donnees ? 'opacity-60' : ''}`}>
                {erreur ? (
                    <div className='flex flex-col items-center gap-3 px-4 py-12 text-center'>
                        <p className='text-sm text-destructive'>{t('aTraiter.chargementEchoue')}</p>
                        <button type='button' onClick={charger} className='inline-flex min-h-[40px] items-center gap-2 rounded-lg border border-border bg-card px-3.5 text-sm font-medium hover:bg-muted'>
                            <LuRefreshCw size={15} /> {t('aTraiter.reessayer')}
                        </button>
                    </div>
                ) : !donnees ? (
                    Array.from({ length: 6 }, (_, i) => <LigneChargement key={i} />)
                ) : donnees.documents.length === 0 ? (
                    filtreActif ? (
                        <div className='flex flex-col items-center gap-3 px-4 py-12 text-center'>
                            <p className='text-sm text-muted-foreground'>{t('aTraiter.aucunResultat')}<br />{t('aTraiter.aucunResultatAide')}</p>
                            <button type='button' onClick={toutAfficher} className='inline-flex min-h-[40px] items-center rounded-lg border border-border bg-card px-3.5 text-sm font-medium hover:bg-muted'>
                                {t('aTraiter.toutAfficher')}
                            </button>
                        </div>
                    ) : (
                        <div className='flex flex-col items-center gap-2 px-4 py-14 text-center'>
                            <LuCheckCircle2 size={28} className='text-green-600' />
                            <p className='text-sm text-muted-foreground'>{t('aTraiter.rienATraiter')}</p>
                        </div>
                    )
                ) : (
                    donnees.documents.map((d) => {
                        const ext = String(d.extension || 'pdf').toLowerCase();
                        const dl = delai(d);
                        const nomDossier = nomCategorie({ libelle_cat: d.dossier?.nom, libelle_cat_en: d.dossier?.nom_en }, i18n.language);
                        const nomDuType = nomType({ libelle: d.type?.nom, libelle_en: d.type?.nom_en }, i18n.language);
                        return (
                            <Link
                                key={d.id}
                                to={`/view/${d.id}/${ext}`}
                                className='grid grid-cols-[2.25rem_minmax(0,1fr)] items-center gap-x-3.5 gap-y-1.5 border-t border-border px-4 py-3 transition-colors first:border-t-0 hover:bg-muted/50 focus:outline-none focus-visible:bg-muted/60 sm:grid-cols-[2.5rem_minmax(0,1fr)_auto]'
                            >
                                <span className={`flex h-9 w-9 items-center justify-center rounded-lg text-[10px] font-bold uppercase sm:h-10 sm:w-10 ${STYLES_EXTENSION[ext] || 'bg-muted text-muted-foreground'}`}>{ext.slice(0, 4)}</span>
                                <span className='min-w-0'>
                                    <span className='block truncate text-sm font-semibold text-foreground max-sm:whitespace-normal'>{d.titre}</span>
                                    <span className='mt-0.5 flex flex-wrap gap-x-2.5 text-xs text-muted-foreground'>
                                        <span>{[nomDossier, nomDuType].filter(Boolean).join(' › ')}</span>
                                        {d.auteur && <span>· {t('aTraiter.deposePar', { auteur: d.auteur })}</span>}
                                    </span>
                                </span>
                                <span className='col-start-2 flex flex-wrap items-center gap-x-3 gap-y-1 sm:col-start-auto sm:flex-col sm:items-end sm:gap-1'>
                                    <span className='inline-flex items-center gap-2 text-xs font-medium text-foreground'>
                                        <span aria-hidden='true' className={`h-2 w-2 rounded-full ${POINT_STATUT[d.statut] || 'bg-neutral-400'}`} />
                                        {t(STATUT_LABELS[d.statut] || d.statut)}
                                        {d.en_retard && <span className='rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-bold text-red-700 dark:bg-red-900/40 dark:text-red-300'>{t('aTraiter.tagRetard')}</span>}
                                    </span>
                                    <span className={`text-xs tabular-nums ${dl.rouge ? 'font-semibold text-red-600 dark:text-red-400' : 'text-muted-foreground'}`}>{dl.texte}</span>
                                </span>
                            </Link>
                        );
                    })
                )}
            </section>

            {donnees && donnees.pages > 1 && (
                <div className='flex flex-wrap items-center justify-between gap-3'>
                    <Pagination currentPage={donnees.page} totalPages={donnees.pages} onPageChange={changerPage} />
                    <p className='mt-6 text-xs text-muted-foreground'>{t('aTraiter.parPage', { count: donnees.par_page })}</p>
                </div>
            )}
        </div>
    );
}

export default DocumentsATraiter;
