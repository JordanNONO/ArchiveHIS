import React, { useEffect, useRef, useState } from 'react';
import { LuMoreHorizontal } from 'react-icons/lu';

const classeIcone = 'inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border bg-card text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';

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

export default MenuActions;
