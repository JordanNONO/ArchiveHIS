import React, { useState } from 'react'
import Home from '../pages/Home'
import EspaceIntervenant from '../pages/EspaceIntervenant'
import TableauDeBordLimite from './TableauDeBordLimite'
import { accesDe } from '../utils/acces'
import OnboardingTour from './OnboardingTour'
import { onboardingDejaVu, marquerOnboardingVu } from '../utils/onboarding'

const ROLES_DEPOT = ['Intervenant', 'Beneficiaire']

/**
 * Aiguille la route "/" selon le rôle : un compte dépôt (intervenant, bénéficiaire)
 * n'a pas de tableau de bord d'archive, seulement son espace de dépôt. C'est
 * aussi le point de passage unique de tout le monde vers son tableau de bord,
 * donc l'endroit naturel pour proposer le tour de bienvenue à la toute
 * première connexion, quel que soit le profil.
 */
function RouteAccueil() {
  const user = JSON.parse(sessionStorage.getItem('user') || '{}')
  const estDepot = ROLES_DEPOT.includes(user?.role)
  const acces = accesDe(user)
  const [afficherBienvenue, setAfficherBienvenue] = useState(() => !onboardingDejaVu(user?.id))

  function fermerBienvenue() {
    marquerOnboardingVu(user?.id)
    setAfficherBienvenue(false)
  }

  return (
    <>
      {estDepot ? <EspaceIntervenant /> : (acces.limite ? <TableauDeBordLimite acces={acces} /> : <Home />)}
      {/* Le tour de bienvenue présente toute l'application : inutile à un compte limité. */}
      {afficherBienvenue && !acces.limite && (
        <OnboardingTour profil={estDepot ? 'depot' : 'personnel'} onTermine={fermerBienvenue} />
      )}
    </>
  )
}

export default RouteAccueil
