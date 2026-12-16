import React, { useCallback, useState } from 'react'
import { FiLock } from "react-icons/fi"
import { toastErreur } from '../utils/erreurs'
import { IoMailOutline } from "react-icons/io5"
import { LuLoader2, LuEye, LuEyeOff, LuLock } from "react-icons/lu"
import { Link, useLocation } from 'react-router-dom'
import { toast } from 'react-toastify'
import { useTranslation } from 'react-i18next'
import { loginAPI } from '../api/routes/auth'
import { EnTeteMobileHis, PanneauMarqueHis } from '../components/MarqueHis'
import LanguageSwitcher from '../components/LanguageSwitcher'
import { demanderSplash, MODE_SPLASH_FIN } from '../utils/splash'
import { deverrouillerAudio } from '../utils/sonSplash'
import { EcranSplash } from '../components/accueil/SplashConnexion'
import ChoixEspace from '../components/ChoixEspace'
import { lireEspace, nomEspace, oublierEspace } from '../utils/espace'

function Login() {
	const { t } = useTranslation()
	// Arrivée après une fermeture automatique pour inactivité (voir
	// AlerteInactivite.jsx) : on l'explique, et l'adresse est déjà remplie.
	const { state } = useLocation()
	const sessionExpiree = state?.raison === 'inactivite'
	// Page visée avant d'être renvoyé ici (voir PrivateRoute.jsx) — seulement
	// un chemin interne : « //autre-site.com » ou une adresse complète
	// enverraient vers un autre site après la connexion.
	const retourApresConnexion = typeof state?.depuis === 'string'
		&& state.depuis.startsWith('/') && !state.depuis.startsWith('//') && !state.depuis.startsWith('/login')
		? state.depuis
		: '/'
	const [user, setUser] = useState({ email: state?.email || "", password: "" })
	const [loading, setLoading] = useState(false)
	const [showPassword, setShowPassword] = useState(false)
	const [splashVisible, setSplashVisible] = useState(false)
	// Trois espaces (HisDocs, Perstidoc, AG Doc) : on choisit d'abord, puis la connexion est celle d'aujourd'hui.
	const [espace, setEspace] = useState(lireEspace())
	const [sansChoix, setSansChoix] = useState(false)
	const ignorerChoix = useCallback(() => setSansChoix(true), [])

	function onChangeData(e) {
		setUser((prevData) => ((
			{
				...prevData,
				[e.target.id]: e.target.value
			}
		)))
	}

	function handSubmit(e) {
		e.preventDefault()
		if (Object.keys(user).filter((u) => user[u] === "").length === 0) {
			// Avant tout await : les navigateurs mobiles n'autorisent le son du
			// splash que dans la foulée immédiate du toucher sur « Se connecter ».
			deverrouillerAudio()
			setLoading(true)
			const { email, password } = user
			loginAPI({ login: email, password }).then(async function (response) {
				setLoading(false)
				if (response.status === 200) {
					const { token } = await response.json()
					sessionStorage.setItem("token", token)
					// Le splash (et son son) se joue ICI, sur la même page que le
					// toucher : un rechargement ferait perdre l'autorisation de jouer
					// un son sur mobile. L'appli n'en reprend que la dernière image
					// après le rechargement (voir utils/splash.js, mode 'fin').
					demanderSplash(MODE_SPLASH_FIN)
					setSplashVisible(true)
					return;
				} else {
					toast.error(t('login.identifiantsIncorrects'))
					return;
				}
			}).catch((err) => {
				setLoading(false)
				console.log(err)
				toastErreur(err)
			})
		} else {
			toast.warning(t('commun.champsObligatoires'))
		}
	}

	if (!espace && !sansChoix) return <ChoixEspace onChoisi={setEspace} onIgnorer={ignorerChoix} />

	return (
		<div className='min-h-screen w-full flex flex-col lg:flex-row bg-background relative'>
			<div className='absolute top-4 right-4 z-10'>
				<LanguageSwitcher variant='light' />
			</div>
			<PanneauMarqueHis />

			<div className='flex flex-1 items-center justify-center px-5 py-10 sm:px-8'>
				<div className='w-full max-w-sm'>
					<EnTeteMobileHis />

					{sessionExpiree && (
						<div role='status' className='flex items-start gap-3 rounded-2xl border border-accent/40 bg-accent/10 px-4 py-3 mb-6'>
							<span className='flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-accent text-accent-foreground'>
								<LuLock size={15} />
							</span>
							<div>
								<p className='text-sm font-semibold text-foreground'>{t('login.sessionExpireeTitre')}</p>
								<p className='text-xs text-muted-foreground mt-0.5 leading-relaxed'>{t('login.sessionExpireeMessage', { app: nomEspace() })}</p>
							</div>
						</div>
					)}

					<h2 className='text-2xl font-semibold text-foreground'>{sessionExpiree ? t('login.titreReconnexion') : t('login.titre')}</h2>
					<p className='text-sm text-muted-foreground mt-1.5 mb-8'>{t('login.sousTitre', { app: nomEspace() })}</p>

					<form onSubmit={handSubmit} className='flex flex-col gap-5'>
						<div>
							<label htmlFor='email' className='block text-sm font-medium mb-1.5 text-foreground'>{t('login.email')}</label>
							<div className='relative'>
								<IoMailOutline className='absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground' size={17} />
								<input
									type='text'
									placeholder='vous@hisvie.com'
									onChange={onChangeData}
									defaultValue={state?.email || ''}
									id='email'
									className='w-full rounded-2xl border-[1.5px] border-border bg-background pl-10 pr-3 py-2.5 text-base sm:text-sm focus:outline-none focus:ring-4 focus:ring-primary/15 focus:border-primary transition-shadow'
								/>
							</div>
						</div>

						<div>
							<div className='flex items-center justify-between mb-1.5'>
								<label htmlFor='password' className='block text-sm font-medium text-foreground'>{t('login.motDePasse')}</label>
								<Link to='/mot-de-passe-oublie' className='text-xs text-primary hover:underline'>{t('login.motDePasseOublie')}</Link>
							</div>
							<div className='relative'>
								<FiLock className='absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground' size={16} />
								<input
									type={showPassword ? 'text' : 'password'}
									onChange={onChangeData}
									autoFocus={sessionExpiree}
									id='password'
									placeholder='••••••••'
									className='w-full rounded-2xl border-[1.5px] border-border bg-background pl-10 pr-10 py-2.5 text-base sm:text-sm focus:outline-none focus:ring-4 focus:ring-primary/15 focus:border-primary transition-shadow'
								/>
								<button
									type='button'
									onClick={() => setShowPassword((v) => !v)}
									className='absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground transition-colors'
									tabIndex={-1}
								>
									{showPassword ? <LuEyeOff size={16} /> : <LuEye size={16} />}
								</button>
							</div>
						</div>

						<button
							type='submit'
							disabled={loading}
							className='inline-flex items-center justify-center gap-2 rounded-2xl bg-gradient-to-br from-accent to-[#D9A80A] px-4 py-3 text-sm font-bold text-accent-foreground shadow-lg shadow-accent/40 transition-all duration-150 active:scale-95 disabled:opacity-60 disabled:shadow-none mt-2'
						>
							{loading && <LuLoader2 size={16} className='animate-spin' />}
							{loading ? t('login.connexionEnCours') : t('login.seConnecter')}
						</button>
					</form>

					<p className='text-center text-xs text-muted-foreground mt-8'>
						{t('login.pasDeCompte')} <Link to='/inscription' className='text-primary hover:underline'>{t('login.creerCompte')}</Link>
					</p>
					{espace && (
						<p className='text-center text-xs text-muted-foreground mt-3'>
							<button type='button' onClick={() => { oublierEspace(); setEspace(null) }} className='text-primary hover:underline'>{t('espaces.changer')}</button>
						</p>
					)}
				</div>
			</div>
			{splashVisible && <EcranSplash onTermine={() => { window.location.href = retourApresConnexion }} />}
		</div>
	)
}

export default Login
