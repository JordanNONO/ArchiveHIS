import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { messageErreur } from '../utils/erreurs';
import { LuBell, LuCheck, LuCheckCircle2, LuRefreshCw, LuSearch, LuX } from 'react-icons/lu';
import MenuDeroulant from '../components/MenuDeroulant';
import Pagination from '../components/Pagination';
import TableauTraitement from '../components/traitement/TableauTraitement';
import RelancePopover from '../components/traitement/RelancePopover';
import VoletTraitement from '../components/traitement/VoletTraitement';
import { getCompteursTraitement, getListeTraitement } from '../api/routes/traitement';
import { marquerAppelTraite } from '../api/routes/appel';
import { marquerChequeTraite } from '../api/routes/cheque';
import { resoudreCourrier, transitionDocument } from '../api/routes/document';
import { avecParamsGlobaux, remplacementSilencieux } from '../utils/paramsUrl';
import { nomCategorie } from '../utils/libelleLocalise';
import { FAMILLES, lienElement } from '../utils/traitement';

/**
 * « À traiter » : une file unique pour ce qui attend une action de l'équipe —
 * documents, courriers, appels, chèques — avec, pour documents, courriers et
 * appels, la relance de la bonne personne sans quitter la liste.
 *
 * Le nombre « N à traiter » de la barre du haut est celui de l'onglet
 * Documents. Famille, filtre, recherche, tri et page vivent dans l'adresse :
 * « retour » depuis un élément ramène à la même liste, au même endroit.
 */

const TRIS_VALIDES = {
    documents: ['h', 'titre', 'statut', 'ech'],
    courriers: ['h', 'objet', 'adresse', 'ech'],
    appels: ['h', 'nom', 'objet'],
    cheques: ['h', 'emetteur', 'montant'],
};
const FILTRES_PAR_FAMILLE = {
    documents: ['tous', 'retard', 'attente', 'rejetes', 'jamais', 'relance'],
    courriers: ['tous', 'retard', 'jamais', 'relance'],
    appels: ['tous', 'retard', 'jamais', 'relance'],
    cheques: ['tous'],
};

/** Sens par défaut d'une colonne : l'attente la plus longue et le plus gros montant d'abord. */
const sensParDefaut = (tri) => (tri === 'h' || tri === 'montant' ? 'desc' : 'asc');

function lireUrl(sp) {
    const famille = FAMILLES.includes(sp.get('famille')) ? sp.get('famille') : 'documents';
    const tri = TRIS_VALIDES[famille].includes(sp.get('tri')) ? sp.get('tri') : 'h';
    const sens = ['asc', 'desc'].includes(sp.get('sens')) ? sp.get('sens') : sensParDefaut(tri);
    const filtre = FILTRES_PAR_FAMILLE[famille].includes(sp.get('filtre')) ? sp.get('filtre') : 'tous';

    return {
        famille, tri, sens, filtre,
        q: sp.get('q') || '',
        dossier: famille === 'documents' ? (sp.get('dossier') || '') : '',
        mien: sp.get('mien') === '1',
        page: Math.max(1, Number(sp.get('page')) || 1),
    };
}

function LigneChargement() {
    return (
        <div className='flex animate-pulse items-center gap-4 border-b border-border/60 px-4 py-3.5 last:border-b-0'>
            <div className='h-4 w-4 rounded bg-muted' />
            <div className='flex flex-1 flex-col gap-2'>
                <div className='h-3.5 w-1/2 rounded bg-muted' />
                <div className='h-3 w-1/3 rounded bg-muted' />
            </div>
            <div className='h-3.5 w-16 rounded bg-muted' />
            <div className='h-8 w-24 rounded-lg bg-muted' />
        </div>
    );
}

function ATraiter() {
    const { t, i18n } = useTranslation();
    const navigate = useNavigate();
    const [searchParams, setSearchParams] = useSearchParams();
    const initial = useRef(lireUrl(searchParams)).current;

    const [famille, setFamille] = useState(initial.famille);
    const [filtre, setFiltre] = useState(initial.filtre);
    const [saisie, setSaisie] = useState(initial.q);
    const [recherche, setRecherche] = useState(initial.q);
    const [dossier, setDossier] = useState(initial.dossier);
    const [mien, setMien] = useState(initial.mien);
    const [tri, setTri] = useState({ cle: initial.tri, sens: initial.sens });
    const [page, setPage] = useState(initial.page);

    const [compteurs, setCompteurs] = useState(null);
    const [donnees, setDonnees] = useState(null);
    const [dossiers, setDossiers] = useState([]);
    const [chargement, setChargement] = useState(true);
    const [erreur, setErreur] = useState(false);
    const [rechargement, setRechargement] = useState(0);

    const [selection, setSelection] = useState(() => new Set());
    const [voletId, setVoletId] = useState(null);
    const [relance, setRelance] = useState(null);
    const numeroRequete = useRef(0);
    const listeRef = useRef(null);

    const droits = compteurs?.droits;
    const famillesVisibles = FAMILLES.filter((f) => (compteurs ? compteurs.droits.familles[f] : f !== 'appels'));
    const peutRelancer = famille !== 'cheques' && !!droits?.relancer?.[famille];
    const peutTraiter = !!droits?.traiter?.[famille];
    const cleListe = donnees?.documents ? 'documents' : 'elements';
    const lignes = donnees ? (donnees[cleListe] || []) : [];
    const elementVolet = voletId !== null ? lignes.find((e) => e.id === voletId) : null;

    // ------------------------------------------------------------- Chargement

    const chargerCompteurs = useCallback(async () => {
        try {
            const res = await getCompteursTraitement();
            if (res.ok) setCompteurs(await res.json());
        } catch { /* les onglets restent sans nombre */ }
    }, []);

    useEffect(() => { chargerCompteurs(); }, [chargerCompteurs]);

    // Une famille interdite (adresse partagée, droit retiré) : retour aux documents.
    useEffect(() => {
        if (compteurs && !compteurs.droits.familles[famille]) { setFamille('documents'); setPage(1); }
    }, [compteurs, famille]);

    // La frappe n'interroge le serveur qu'une fois la saisie posée.
    useEffect(() => {
        if (saisie === recherche) return undefined;
        const minuteur = setTimeout(() => { setRecherche(saisie); setPage(1); }, 300);
        return () => clearTimeout(minuteur);
    }, [saisie, recherche]);

    useEffect(() => {
        const params = { famille };
        if (filtre !== 'tous') params.filtre = filtre;
        if (recherche) params.q = recherche;
        if (dossier) params.dossier = dossier;
        if (mien) params.mien = '1';
        if (tri.cle !== 'h') params.tri = tri.cle;
        if (tri.sens !== sensParDefaut(tri.cle)) params.sens = tri.sens;
        if (page > 1) params.page = String(page);
        setSearchParams(avecParamsGlobaux(params), remplacementSilencieux());
    }, [famille, filtre, recherche, dossier, mien, tri, page, setSearchParams]);

    const charger = useCallback(async () => {
        const numero = ++numeroRequete.current;
        setChargement(true);
        setErreur(false);
        try {
            const res = await getListeTraitement(famille, { filtre, q: recherche, dossier, mien, tri: tri.cle, sens: tri.sens, page });
            if (!res.ok) throw new Error(String(res.status));
            const corps = await res.json();
            // Une réponse arrivée après une requête plus récente est périmée : on l'ignore.
            if (numero !== numeroRequete.current) return;
            setDonnees(corps);
            if (corps.dossiers) setDossiers(corps.dossiers);
            // Moins de pages que celle demandée (des éléments ont été traités entre-temps) : la dernière.
            if (corps.pages > 0 && page > corps.pages) setPage(corps.pages);
        } catch {
            if (numero === numeroRequete.current) setErreur(true);
        } finally {
            if (numero === numeroRequete.current) setChargement(false);
        }
    }, [famille, filtre, recherche, dossier, mien, tri, page]);

    // eslint-disable-next-line react-hooks/exhaustive-deps
    useEffect(() => { charger(); }, [charger, rechargement]);

    // ---------------------------------------------------------------- Actions

    function changerFamille(f) {
        if (f === famille) return;
        setFamille(f);
        setFiltre('tous'); setSaisie(''); setRecherche(''); setDossier(''); setMien(false);
        setTri({ cle: 'h', sens: 'desc' }); setPage(1);
        setSelection(new Set()); setVoletId(null); setRelance(null);
        setDonnees(null);
    }
    const changerFiltre = (v) => { setFiltre(v); setPage(1); };
    const changerDossier = (v) => { setDossier(v); setPage(1); };
    const basculerMien = () => { setMien((m) => !m); setPage(1); };
    function trierPar(cle) {
        setTri((actuel) => (actuel.cle === cle ? { cle, sens: actuel.sens === 'asc' ? 'desc' : 'asc' } : { cle, sens: sensParDefaut(cle) }));
        setPage(1);
    }
    function changerPage(p) {
        setPage(p);
        listeRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    function toutAfficher() {
        setFiltre('tous'); setSaisie(''); setRecherche(''); setDossier(''); setMien(false); setPage(1);
    }

    const basculer = (id) => setSelection((s) => { const n = new Set(s); if (n.has(id)) n.delete(id); else n.add(id); return n; });
    const toutBasculer = (ids, coche) => setSelection((s) => { const n = new Set(s); ids.forEach((id) => (coche ? n.add(id) : n.delete(id))); return n; });

    function ouvrirRelance(elements, ancre) { setRelance({ elements, ancre }); }

    function apresRelance(resultats) {
        const ok = resultats.filter((r) => r.relance);
        const ko = resultats.filter((r) => r.erreur);
        setRelance(null);
        if (ok.length) {
            // L'historique de la ligne se met à jour tout de suite, sans recharger la liste.
            setDonnees((d) => (d ? { ...d, [cleListe]: (d[cleListe] || []).map((e) => {
                const r = ok.find((x) => x.id === e.id);
                return r ? { ...e, relances: [r.relance, ...(e.relances || [])] } : e;
            }) } : d));
            setSelection(new Set());
            toast.success(ok.length === 1 ? t('aTraiter.relanceEnvoyee', { count: ok[0].destinataires || 1 }) : t('aTraiter.relanceGroupeeEnvoyee', { count: ok.length }));
        }
        if (ko.length) toast.error(ok.length ? t('aTraiter.relanceGroupeePartielle', { ok: ok.length, echec: ko.length }) : ko[0].erreur);
    }

    async function marquer(e) {
        const appels = {
            appels: () => marquerAppelTraite(e.id),
            cheques: () => marquerChequeTraite(e.id),
            courriers: () => resoudreCourrier(e.id, { etat_courrier: 'Traité' }),
            documents: () => transitionDocument(e.id, { nouveau_statut: 'VALIDE_ET_TRAITE' }),
        };
        const res = await appels[famille]().catch(() => null);
        if (res?.ok) return null;
        const corps = res ? await res.json().catch(() => ({})) : {};
        return await messageErreur(res, corps);
    }

    async function traiter(e) {
        // Valider un document prévient les personnes concernées : on demande d'abord.
        if (famille === 'documents' && !window.confirm(t('aTraiter.confirmerValidation'))) return;
        const echec = await marquer(e);
        if (echec) { toast.error(echec); return; }
        toast.success(t('aTraiter.marqueTraite'));
        setSelection((s) => { const n = new Set(s); n.delete(e.id); return n; });
        if (voletId === e.id) setVoletId(null);
        setRechargement((n) => n + 1);
        chargerCompteurs();
    }

    async function traiterSelection() {
        const ids = [...selection];
        if (famille === 'documents' && !window.confirm(t('aTraiter.confirmerValidationN', { count: ids.length }))) return;
        let ok = 0;
        let derniereErreur = null;
        for (const id of ids) {
            // eslint-disable-next-line no-await-in-loop
            const echec = await marquer({ id });
            if (echec) derniereErreur = echec; else ok += 1;
        }
        setSelection(new Set());
        setRechargement((n) => n + 1);
        chargerCompteurs();
        if (ok) toast.success(ok === 1 ? t('aTraiter.marqueTraite') : t('aTraiter.marquesTraites', { count: ok }));
        if (derniereErreur) toast.error(derniereErreur);
    }

    // ------------------------------------------------------------------ Rendu

    const optionsSituation = FILTRES_PAR_FAMILLE[famille].map((cle) => {
        const n = donnees?.compteurs?.[cle];
        const libelle = t(`aTraiter.sit_${cle}`);
        return { value: cle, label: cle === 'tous' || n === undefined ? libelle : `${libelle} (${n})` };
    });
    const optionsDossier = [
        { value: '', label: t('aTraiter.tousLesDossiers') },
        ...dossiers.map((d) => ({ value: String(d.id), label: `${nomCategorie({ libelle_cat: d.nom, libelle_cat_en: d.nom_en }, i18n.language)} (${d.total})` })),
    ];
    const filtreActif = filtre !== 'tous' || recherche !== '' || dossier !== '' || mien;

    return (
        <div className='flex w-full flex-col px-4 pb-24 pt-6 sm:px-6 lg:px-8'>
            <header>
                <h1 className='text-2xl font-semibold tracking-tight text-foreground'>{t('aTraiter.titre')}</h1>
                <p className='mt-1 max-w-[70ch] text-sm text-muted-foreground'>{t('aTraiter.sousTitre')}</p>
            </header>

            <nav role='tablist' aria-label={t('aTraiter.familles')} className='mt-5 flex gap-1 overflow-x-auto border-b border-border'>
                {famillesVisibles.map((f) => {
                    const c = compteurs?.familles?.[f];
                    const actif = f === famille;
                    return (
                        <button
                            key={f}
                            type='button'
                            role='tab'
                            aria-selected={actif}
                            onClick={() => changerFamille(f)}
                            className={`-mb-px inline-flex min-h-[46px] shrink-0 items-center gap-2.5 border-b-2 px-3.5 text-sm transition-colors ${actif
                                ? 'border-primary font-semibold text-primary'
                                : 'border-transparent font-medium text-muted-foreground hover:text-foreground'}`}
                        >
                            {t(`aTraiter.famille_${f}`)}
                            {c && <span className={`rounded-full px-2 py-px text-xs font-semibold tabular-nums ${actif ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground'}`}>{c.total}</span>}
                            {c && c.retard > 0 && <span className='rounded-full bg-red-100 px-2 py-px text-[11px] font-bold tabular-nums text-red-700 dark:bg-red-900/40 dark:text-red-300'>{t('aTraiter.enRetardCompte', { count: c.retard })}</span>}
                        </button>
                    );
                })}
            </nav>

            <div className='mt-4 flex flex-wrap items-center gap-2.5'>
                <label className='relative min-w-0 flex-1 basis-[240px] sm:max-w-[360px]'>
                    <span className='sr-only'>{t('aTraiter.rechercher')}</span>
                    <LuSearch size={15} aria-hidden='true' className='pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground' />
                    <input
                        type='search'
                        value={saisie}
                        onChange={(e) => setSaisie(e.target.value)}
                        placeholder={t('aTraiter.rechercher')}
                        autoComplete='off'
                        className='h-10 w-full rounded-[10px] border border-border bg-card pl-9 pr-3 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-2 focus:ring-primary/30'
                    />
                </label>
                {FILTRES_PAR_FAMILLE[famille].length > 1 && (
                    <MenuDeroulant value={filtre} onChange={changerFiltre} options={optionsSituation} className='max-w-full' boutonClassName='h-10 min-w-[190px] max-w-full rounded-[10px] bg-card' />
                )}
                {famille === 'documents' && dossiers.length > 0 && (
                    <MenuDeroulant value={dossier} onChange={changerDossier} options={optionsDossier} className='max-w-full' boutonClassName='h-10 min-w-[190px] max-w-full rounded-[10px] bg-card' />
                )}
                <button
                    type='button'
                    onClick={basculerMien}
                    aria-pressed={mien}
                    className='inline-flex h-10 items-center gap-2.5 rounded-[10px] border border-border bg-card pl-2.5 pr-3 text-sm text-foreground transition-colors hover:bg-muted'
                >
                    <span aria-hidden='true' className={`relative h-[18px] w-[30px] rounded-full transition-colors ${mien ? 'bg-primary' : 'bg-border'}`}>
                        <span className={`absolute left-0.5 top-0.5 h-3.5 w-3.5 rounded-full bg-white shadow transition-transform ${mien ? 'translate-x-3' : ''}`} />
                    </span>
                    {t('aTraiter.mien')}
                </button>
                <span ref={listeRef} aria-live='polite' className='ml-auto scroll-mt-4 text-[13px] text-muted-foreground'>
                    {donnees && t('aTraiter.compteElements', { count: donnees.total_resultats })}
                </span>
            </div>

            <section className={`mt-3.5 overflow-hidden rounded-xl border border-border bg-card shadow-sm transition-opacity ${chargement && donnees ? 'opacity-60' : ''}`}>
                {erreur ? (
                    <div className='flex flex-col items-center gap-3 px-4 py-14 text-center'>
                        <p className='text-sm text-destructive'>{t('aTraiter.chargementEchoue')}</p>
                        <button type='button' onClick={() => setRechargement((n) => n + 1)} className='inline-flex min-h-[40px] items-center gap-2 rounded-lg border border-border bg-card px-3.5 text-sm font-medium hover:bg-muted'>
                            <LuRefreshCw size={15} /> {t('aTraiter.reessayer')}
                        </button>
                    </div>
                ) : !donnees ? (
                    Array.from({ length: 6 }, (_, i) => <LigneChargement key={i} />)
                ) : lignes.length === 0 ? (
                    filtreActif ? (
                        <div className='flex flex-col items-center gap-3 px-4 py-14 text-center'>
                            <p className='text-[15px] font-semibold text-foreground'>{t('aTraiter.rienNeCorrespond')}</p>
                            <p className='text-sm text-muted-foreground'>{t('aTraiter.rienNeCorrespondAide')}</p>
                            <button type='button' onClick={toutAfficher} className='inline-flex min-h-[40px] items-center rounded-lg border border-border bg-card px-3.5 text-sm font-medium hover:bg-muted'>{t('aTraiter.toutAfficher')}</button>
                        </div>
                    ) : (
                        <div className='flex flex-col items-center gap-2 px-4 py-16 text-center'>
                            <LuCheckCircle2 size={30} className='text-green-600' />
                            <p className='text-[15px] font-semibold text-foreground'>{t('aTraiter.toutEstAJour')}</p>
                            <p className='text-sm text-muted-foreground'>{t(`aTraiter.vide_${famille}`)}</p>
                        </div>
                    )
                ) : (
                    <TableauTraitement
                        famille={famille}
                        elements={lignes}
                        tri={tri}
                        selection={selection}
                        droits={droits}
                        onTri={trierPar}
                        onBasculer={basculer}
                        onToutBasculer={toutBasculer}
                        onRelancer={ouvrirRelance}
                        onTraiter={traiter}
                        onDetail={(e) => setVoletId(e.id)}
                        onOuvrir={(e) => navigate(lienElement(e))}
                    />
                )}
            </section>

            {donnees && donnees.pages > 1 && (
                <div className='flex flex-wrap items-center justify-between gap-3'>
                    <Pagination currentPage={donnees.page} totalPages={donnees.pages} onPageChange={changerPage} />
                    <p className='mt-6 text-xs text-muted-foreground'>{t('aTraiter.parPage', { count: donnees.par_page })}</p>
                </div>
            )}

            {selection.size > 0 && (
                <div className='fixed bottom-[calc(18px+env(safe-area-inset-bottom,0px))] left-1/2 z-[70] flex max-w-[calc(100%-24px)] -translate-x-1/2 items-center gap-2 rounded-2xl bg-foreground py-2 pl-4 pr-2 text-background shadow-2xl'>
                    <b className='whitespace-nowrap text-sm tabular-nums'>{t('aTraiter.nSelectionnes', { count: selection.size })}</b>
                    {peutRelancer && (
                        <button type='button' onClick={(ev) => ouvrirRelance(lignes.filter((e) => selection.has(e.id)), ev.currentTarget)} className='inline-flex h-9 items-center gap-1.5 rounded-lg bg-background px-3 text-[13px] font-semibold text-foreground'>
                            <LuBell size={14} aria-hidden='true' /> {t('aTraiter.relancer')}
                        </button>
                    )}
                    {peutTraiter && (
                        <button type='button' onClick={traiterSelection} className={`inline-flex h-9 items-center gap-1.5 rounded-lg px-3 text-[13px] font-semibold ${peutRelancer ? 'bg-background/15 text-background hover:bg-background/25' : 'bg-background text-foreground'}`}>
                            <LuCheck size={14} aria-hidden='true' /> {t('aTraiter.marquerTraite')}
                        </button>
                    )}
                    <button type='button' onClick={() => setSelection(new Set())} aria-label={t('aTraiter.annulerSelection')} title={t('aTraiter.annulerSelection')} className='flex h-9 w-9 items-center justify-center rounded-lg bg-background/15 text-background hover:bg-background/25'>
                        <LuX size={16} />
                    </button>
                </div>
            )}

            {elementVolet && (
                <VoletTraitement
                    element={elementVolet}
                    famille={famille}
                    droits={droits}
                    onFermer={() => setVoletId(null)}
                    onRelancer={ouvrirRelance}
                    onTraiter={traiter}
                    onOuvrir={(e) => navigate(lienElement(e))}
                />
            )}

            <RelancePopover ouverte={relance} famille={famille} onFermer={() => setRelance(null)} onTermine={apresRelance} />
        </div>
    );
}

export default ATraiter;
