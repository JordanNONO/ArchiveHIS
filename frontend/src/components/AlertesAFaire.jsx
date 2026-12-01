import React, { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    LuAlertTriangle, LuArrowUpRight, LuCornerUpLeft, LuEyeOff, LuMoreHorizontal, LuPencil, LuSearch, LuSend, LuSignal, LuSmartphone, LuUndo2,
} from 'react-icons/lu';
import { formaterDate, formaterEuros, joursDepuis, grouperParPersonne, JOURS_AVANT_ROUGE } from '../utils/telephonie';

/**
 * « Ce qui demande une action » de la vue d'ensemble Téléphonie.
 *
 * Une alerte par PERSONNE (son téléphone et sa ligne SIM ne font pas deux
 * alertes), cliquable pour aller à sa ligne, avec une seule action visible —
 * en icône — et le reste dans un menu « ⋯ ». La première version affichait
 * cinq boutons texte par objet : illisible dès qu'il y a une dizaine de
 * départs (retour utilisateur 2026-12-01).
 *
 * Les actions rouvrent les formulaires existants (restitution, incident,
 * remise, fiche de la ligne) : aucune règle de gestion ici, seulement des
 * raccourcis vers celles qui existent.
 */

const classeIcone = 'inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border bg-card text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';
const classeIconePrincipale = 'inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-primary/30 bg-primary/5 text-primary transition-colors hover:bg-primary hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';
const classeTexteCliquable = 'rounded text-left hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';

function libelleObjet(d) {
    return d.appareil ? d.appareil.modele : d.ligne?.numero;
}

// ------------------------------------------------------------------ Menu ⋯

/**
 * Petit menu d'actions. Positionné en `fixed` : la section qui le contient
 * coupe tout ce qui dépasse (coins arrondis), un menu absolu serait rogné sur
 * la dernière alerte. Se ferme au clic extérieur, à Échap et au défilement.
 */
function MenuActions({ libelle, items }) {
    const [position, setPosition] = useState(null);
    const boutonRef = useRef(null);
    const menuRef = useRef(null);
    const ouvert = position !== null;
    const actions = items.filter(Boolean);

    function fermer(rendreLeFocus = false) {
        setPosition(null);
        if (rendreLeFocus) boutonRef.current?.focus();
    }

    function basculer() {
        if (ouvert) { fermer(); return; }
        const r = boutonRef.current.getBoundingClientRect();
        const largeur = 260;
        const hauteur = actions.length * 40 + 16;
        const gauche = Math.min(Math.max(8, r.right - largeur), window.innerWidth - largeur - 8);
        const dessous = r.bottom + 6;
        setPosition({ left: gauche, top: dessous + hauteur > window.innerHeight ? Math.max(8, r.top - 6 - hauteur) : dessous });
    }

    useEffect(() => {
        if (!ouvert) return undefined;
        menuRef.current?.querySelector('button')?.focus();
        const surClic = (e) => {
            if (!menuRef.current?.contains(e.target) && !boutonRef.current?.contains(e.target)) setPosition(null);
        };
        const surTouche = (e) => {
            if (e.key === 'Escape') { e.stopPropagation(); fermer(true); return; }
            if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
            e.preventDefault();
            const boutons = [...menuRef.current.querySelectorAll('button')];
            const i = boutons.indexOf(document.activeElement);
            boutons[(i + (e.key === 'ArrowDown' ? 1 : -1) + boutons.length) % boutons.length]?.focus();
        };
        const surDefilement = () => setPosition(null);
        document.addEventListener('mousedown', surClic);
        document.addEventListener('keydown', surTouche, true);
        window.addEventListener('scroll', surDefilement, true);
        window.addEventListener('resize', surDefilement);
        return () => {
            document.removeEventListener('mousedown', surClic);
            document.removeEventListener('keydown', surTouche, true);
            window.removeEventListener('scroll', surDefilement, true);
            window.removeEventListener('resize', surDefilement);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ouvert]);

    if (actions.length === 0) return null;

    return (
        <>
            <button
                ref={boutonRef}
                type='button'
                onClick={basculer}
                aria-label={libelle}
                title={libelle}
                aria-haspopup='menu'
                aria-expanded={ouvert}
                className={classeIcone}
            >
                <LuMoreHorizontal size={17} />
            </button>
            {ouvert && (
                <div
                    ref={menuRef}
                    role='menu'
                    style={{ position: 'fixed', top: position.top, left: position.left, width: 260 }}
                    className='z-[90] rounded-xl border border-border bg-card p-1.5 shadow-lg'
                >
                    {actions.map((a, i) => (a.separateur ? (
                        <div key={`s${i}`} role='separator' className='my-1 h-px bg-border' />
                    ) : (
                        <button
                            key={a.libelle}
                            type='button'
                            role='menuitem'
                            onClick={() => { fermer(); a.onClick(); }}
                            className='flex min-h-[40px] w-full items-center gap-2.5 rounded-lg px-2.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus:bg-muted focus:outline-none'
                        >
                            <span className='text-muted-foreground'>{a.icone}</span>
                            <span className='min-w-0 flex-grow'>{a.libelle}</span>
                        </button>
                    )))}
                </div>
            )}
        </>
    );
}

// ------------------------------------------------------------ Mise en page

function Carte({ pastille, kicker, classeKicker, titre, onTitre, sous, badge, children, actions }) {
    return (
        <li className='px-5 py-4'>
            <div className='flex items-start gap-3'>
                <span aria-hidden='true' className={`mt-[5px] h-2 w-2 shrink-0 rounded-full ${pastille}`} />
                <div className='min-w-0 flex-grow'>
                    <p className={`text-[11px] font-semibold uppercase tracking-wider ${classeKicker}`}>{kicker}</p>
                    <div className='mt-0.5 flex flex-wrap items-baseline gap-x-3 gap-y-0.5'>
                        {onTitre ? (
                            <button type='button' onClick={onTitre} className={`${classeTexteCliquable} text-[15px] font-semibold text-foreground`}>{titre}</button>
                        ) : (
                            <span className='text-[15px] font-semibold text-foreground'>{titre}</span>
                        )}
                        {sous && <span className='text-sm text-muted-foreground'>{sous}</span>}
                    </div>
                    {children}
                </div>
                <div className='flex shrink-0 items-center gap-1.5'>
                    {badge}
                    {actions}
                </div>
            </div>
        </li>
    );
}

function Badge({ children, titre, rouge }) {
    return (
        <span
            title={titre}
            className={`rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums ${rouge
                ? 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200'
                : 'bg-orange-100 text-orange-900 dark:bg-orange-900/40 dark:text-orange-200'}`}
        >
            {children}
        </span>
    );
}

// ------------------------------------------------- Matériel non restitué

function AlerteNonRestituee({ groupe, peutGerer, peutVoirSortie, actions }) {
    const { t } = useTranslation();
    const { items } = groupe;
    const premier = items[0];
    const jours = joursDepuis(groupe.sorti_le);
    const enRetard = jours !== null && jours >= JOURS_AVANT_ROUGE;
    const plusieurs = items.length > 1;

    const menu = [
        ...(peutGerer ? items.map((d) => ({
            libelle: plusieurs ? t('telephonie.declarerPerduObjet', { objet: libelleObjet(d) }) : t('telephonie.declarerPerdu'),
            icone: <LuAlertTriangle size={15} />,
            onClick: () => actions.declarerPerdu(d),
        })) : []),
        peutVoirSortie && groupe.sortie_ligne_id ? { libelle: t('telephonie.voirSaSortie'), icone: <LuArrowUpRight size={15} />, onClick: () => actions.voirSortie(groupe) } : null,
        peutGerer ? { separateur: true } : null,
        peutGerer ? { libelle: t('telephonie.pasLui'), icone: <LuEyeOff size={15} />, onClick: () => actions.masquer(items) } : null,
    ];

    return (
        <Carte
            pastille={enRetard ? 'bg-red-600' : 'bg-orange-500'}
            kicker={t('telephonie.kickerNonRestitue')}
            classeKicker={enRetard ? 'text-red-700 dark:text-red-400' : 'text-orange-700 dark:text-orange-400'}
            titre={groupe.nom}
            onTitre={() => actions.voirDetention(premier)}
            sous={t('telephonie.sortiLe', { date: formaterDate(groupe.sorti_le) })}
            badge={jours !== null && <Badge rouge={enRetard} titre={t('telephonie.alerteJoursTitre')}>{t('telephonie.alerteJours', { jours })}</Badge>}
            actions={<MenuActions libelle={t('telephonie.actionsAlerte')} items={menu} />}
        >
            <ul className='mt-2.5 divide-y divide-border/60 rounded-lg border border-border/70 bg-muted/20'>
                {items.map((d) => {
                    const decharge = d.remise?.decharge_statut;
                    return (
                        <li key={d.id} className='flex items-center gap-3 py-1.5 pl-3 pr-1.5'>
                            <span className='text-muted-foreground'>{d.appareil ? <LuSmartphone size={15} /> : <LuSignal size={15} />}</span>
                            <div className='min-w-0 flex-grow'>
                                <button type='button' onClick={() => actions.voirDetention(d)} className={`${classeTexteCliquable} block max-w-full truncate text-sm text-foreground ${d.appareil ? '' : 'tabular-nums'}`}>
                                    {libelleObjet(d)}
                                </button>
                                {decharge === 'signee' && <p className='text-xs text-green-700 dark:text-green-400'>{t('telephonie.alerteDechargeSignee')}</p>}
                                {decharge === 'a_signer' && <p className='text-xs font-medium text-orange-700 dark:text-orange-400'>{t('telephonie.alerteDechargeNonSignee')}</p>}
                            </div>
                            {peutGerer && (
                                <button
                                    type='button'
                                    onClick={() => actions.cloturer(d)}
                                    title={t('telephonie.marquerRestitueObjet', { objet: libelleObjet(d) })}
                                    aria-label={t('telephonie.marquerRestitueObjet', { objet: libelleObjet(d) })}
                                    className={classeIconePrincipale}
                                >
                                    <LuCornerUpLeft size={16} />
                                </button>
                            )}
                        </li>
                    );
                })}
            </ul>
        </Carte>
    );
}

// ------------------------------------------------------- Ligne sans détenteur

function AlerteLigneLibre({ l, peutGerer, actions }) {
    const { t } = useTranslation();
    const menu = peutGerer ? [
        { libelle: t('telephonie.suspendreResilier'), icone: <LuPencil size={15} />, onClick: () => actions.modifierLigne(l) },
        { libelle: t('telephonie.voirLaLigneSim'), icone: <LuSearch size={15} />, onClick: () => actions.voirLigne(l) },
    ] : [];

    return (
        <Carte
            pastille='bg-orange-500'
            kicker={t('telephonie.kickerLigneLibre')}
            classeKicker='text-orange-700 dark:text-orange-400'
            titre={l.numero}
            onTitre={() => actions.voirLigne(l)}
            sous={t('telephonie.libreDepuis', { date: formaterDate(l.libre_depuis) })}
            badge={<Badge titre={t('telephonie.coutMensuelTitre')}>{t('telephonie.coutParMois', { cout: formaterEuros(l.cout_mensuel) })}</Badge>}
            actions={(
                <>
                    {peutGerer ? (
                        <button type='button' onClick={() => actions.attribuerLigne(l)} title={t('telephonie.attribuerLigne')} aria-label={t('telephonie.attribuerLigne')} className={classeIconePrincipale}>
                            <LuSend size={16} />
                        </button>
                    ) : (
                        <button type='button' onClick={() => actions.voirLigne(l)} title={t('telephonie.voirLaLigneSim')} aria-label={t('telephonie.voirLaLigneSim')} className={classeIcone}>
                            <LuSearch size={16} />
                        </button>
                    )}
                    <MenuActions libelle={t('telephonie.actionsAlerte')} items={menu} />
                </>
            )}
        >
            {l.perdu_depuis_libre > 0 && (
                <p className='mt-1 text-xs font-medium text-orange-700 dark:text-orange-400'>{t('telephonie.dejaPaye', { total: formaterEuros(l.perdu_depuis_libre) })}</p>
            )}
        </Carte>
    );
}

// --------------------------------------------------------------- Engagement

function AlerteEngagement({ e, actions }) {
    const { t } = useTranslation();

    return (
        <Carte
            pastille='bg-orange-500'
            kicker={t('telephonie.kickerEngagement')}
            classeKicker='text-orange-700 dark:text-orange-400'
            titre={t('telephonie.engagementTitre', { operateur: e.operateur, date: formaterDate(e.echeance) })}
            onTitre={() => actions.voirEcheance(e)}
            sous={t('telephonie.engagementSous', { nombre: e.nombre, cout: formaterEuros(e.cout_mensuel_total) })}
            badge={<Badge titre={t('telephonie.alerteEngagementJoursTitre')}>{t('telephonie.dansJours', { jours: e.jours_restants })}</Badge>}
            actions={(
                <button type='button' onClick={() => actions.voirEcheance(e)} title={t('telephonie.voirLesLignes')} aria-label={t('telephonie.voirLesLignes')} className={classeIconePrincipale}>
                    <LuSearch size={16} />
                </button>
            )}
        />
    );
}

// ------------------------------------------------------------ Masquées

/** Alertes masquées par « Ce n'est pas lui » : gardées visibles pour pouvoir les rétablir. */
function AlertesMasquees({ groupes, peutGerer, onRetablir }) {
    const { t } = useTranslation();
    const [ouvert, setOuvert] = useState(false);
    if (!groupes.length) return null;

    return (
        <div className='border-t border-border px-5 py-3'>
            <button
                type='button'
                onClick={() => setOuvert((o) => !o)}
                aria-expanded={ouvert}
                className='inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground'
            >
                <LuEyeOff size={13} />
                {t('telephonie.alertesMasquees', { count: groupes.length })}
                <span aria-hidden='true'>·</span>
                {ouvert ? t('telephonie.masquerLaListe') : t('telephonie.afficherLaListe')}
            </button>
            {ouvert && (
                <ul className='mt-2.5 flex flex-col gap-2'>
                    {groupes.map((g) => (
                        <li key={g.cle} className='flex items-center gap-3 rounded-lg bg-muted/40 py-1.5 pl-3 pr-1.5'>
                            <div className='min-w-0 flex-grow'>
                                <p className='truncate text-sm font-medium text-foreground'>
                                    {g.nom} <span className='font-normal text-muted-foreground'>— {g.items.map(libelleObjet).join(' · ')}</span>
                                </p>
                                <p className='text-xs text-muted-foreground'>
                                    {t('telephonie.masqueePar', { motif: g.items[0].alerte_ignoree_motif, date: formaterDate(g.items[0].alerte_ignoree_le) })}
                                </p>
                            </div>
                            {peutGerer && (
                                <button
                                    type='button'
                                    onClick={() => onRetablir(g.items)}
                                    title={t('telephonie.retablirAlerte')}
                                    aria-label={t('telephonie.retablirAlerte')}
                                    className={classeIcone}
                                >
                                    <LuUndo2 size={16} />
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

// ---------------------------------------------------------------- Section

function AlertesAFaire({ alertes, nbAlertes, peutGerer, peutVoirSortie, actions }) {
    const { t } = useTranslation();
    const groupes = grouperParPersonne(alertes.materiel_non_restitue);
    const groupesMasques = grouperParPersonne(alertes.materiel_ignore || []);

    return (
        <section className='overflow-hidden rounded-xl border border-border bg-card'>
            <div className='flex items-center justify-between gap-3 border-b border-border px-5 py-4'>
                <h2 className='flex items-center gap-2 text-sm font-semibold text-foreground'>
                    <LuAlertTriangle size={16} className={nbAlertes ? 'text-orange-600' : 'text-muted-foreground'} />
                    {t('telephonie.aFaire')}
                </h2>
                {nbAlertes > 0 && <span className='text-xs tabular-nums text-muted-foreground'>{nbAlertes}</span>}
            </div>
            {nbAlertes === 0 ? (
                <p className='px-4 py-10 text-center text-sm text-muted-foreground'>{t('telephonie.rienAFaire')}</p>
            ) : (
                <ul className='divide-y divide-border/60'>
                    {groupes.map((g) => (
                        <AlerteNonRestituee key={`m${g.cle}`} groupe={g} peutGerer={peutGerer} peutVoirSortie={peutVoirSortie} actions={actions} />
                    ))}
                    {alertes.lignes_facturees_inutilement.map((l) => (
                        <AlerteLigneLibre key={`l${l.id}`} l={l} peutGerer={peutGerer} actions={actions} />
                    ))}
                    {alertes.engagements_proches.map((e) => (
                        <AlerteEngagement key={`e${e.echeance}`} e={e} actions={actions} />
                    ))}
                </ul>
            )}
            <AlertesMasquees groupes={groupesMasques} peutGerer={peutGerer} onRetablir={actions.retablir} />
        </section>
    );
}

export default AlertesAFaire;
