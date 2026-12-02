import React from 'react'
import { useTranslation } from 'react-i18next'
import hisLogo from '../assets/his-badge.png'
import LogoSaisonnier from './LogoSaisonnier'

/**
 * L'identité HIS des écrans d'entrée (choix de l'application, connexion) :
 * le panneau bleu de gauche sur grand écran, et son équivalent compact en
 * haut de page sur téléphone. Partagé pour que les deux écrans se suivent
 * sans que rien ne bouge d'une étape à l'autre.
 */
export function PanneauMarqueHis() {
	const { t } = useTranslation()
	return (
		<div className='hidden lg:flex lg:w-1/2 relative flex-col items-center justify-center bg-gradient-to-b from-[#1B365D] to-[#0A0F16] p-12 overflow-hidden'>
			{/* Même mesh animé que les wizards (animate-wizard-drift-a/b, définis
			    globalement dans index.css/tailwind.config.js). */}
			<div className='absolute -top-24 -left-24 w-72 h-72 rounded-full bg-primary/30 blur-3xl animate-wizard-drift-a' />
			<div className='absolute bottom-0 right-0 w-96 h-96 rounded-full bg-accent/10 blur-3xl animate-wizard-drift-b' />
			<div className='relative flex flex-col items-center text-center gap-5 max-w-sm'>
				<div className='relative'>
					<div className='absolute inset-0 rounded-full bg-accent/25 blur-xl scale-125' />
					<div className='relative w-28 h-28 rounded-full bg-white shadow-lg ring-4 ring-white/5'>
						<img src={hisLogo} alt="Hetep Iaout Services" className='w-full h-full object-cover rounded-full' />
						<LogoSaisonnier />
					</div>
				</div>
				<div>
					<h1 className='text-white text-xl font-semibold tracking-wide'>{t('commun.entreprise')}</h1>
					<p className='text-white/40 text-sm mt-2 leading-relaxed'>
						{t('login.descriptionEntreprise')}
					</p>
				</div>
				<div className='h-px w-16 bg-white/10' />
				<p className='text-white/30 text-xs italic'>{t('commun.slogan')}</p>
			</div>
		</div>
	)
}

export function EnTeteMobileHis() {
	const { t } = useTranslation()
	return (
		<div className='lg:hidden flex flex-col items-center gap-3 mb-8'>
			<div className='relative w-16 h-16 rounded-full bg-primary/10 ring-1 ring-primary/15'>
				<img src={hisLogo} alt="Hetep Iaout Services" className='w-full h-full object-cover rounded-full' />
				<LogoSaisonnier />
			</div>
			<div className='text-center'>
				<h1 className='text-foreground text-sm font-semibold'>{t('commun.entreprise')}</h1>
				<p className='text-muted-foreground text-xs mt-0.5'>{t('commun.sousTitreArchive')}</p>
			</div>
		</div>
	)
}
