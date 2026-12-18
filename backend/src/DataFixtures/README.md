# Données d'exemple

`make fixtures [REFERENCE_DATE=AAAA-MM-JJ]` recharge la base de développement
(`doctrine:fixtures:load`). Ces données servent aussi à l'instance de démonstration : `app:demo:reset`
(`Security/Demo/DemoReset`) les recharge au premier démarrage, puis chaque jour à 4 h UTC.

- **Date de référence** (`ReferenceDate`) : aucune date absolue dans une fixture. Injectez
  `ReferenceDate` et écrivez `$this->referenceDate->at('+30 days 14:00', 'Europe/Paris')`.
- **Comptes** (`AccountFixtures`, `DemoAccounts`) : un compte de démonstration par rôle
  (mot de passe public `DemoAccounts::PASSWORD`), marqués `demo` donc verrouillés en mode
  démonstration. Hors mode démonstration, un super-administrateur local
  (`DemoAccounts::LOCAL_SUPER_ADMIN`, même mot de passe, secret TOTP
  `DemoAccounts::LOCAL_SUPER_ADMIN_TOTP_SECRET`).
- **Ajouter les données d'un domaine** : une classe `<Domaine>Fixtures extends Fixture implements
  DependentFixtureInterface`, dépendante d'`AccountFixtures`, qui rattache ses objets aux comptes :
  `$this->getReference(AccountFixtures::ref('GL'), User::class)` (codes : AD, GL, GE, RE, AN, BE,
  PA ; SA hors démonstration seulement).
- **Évènement en cours** (`LiveEventFixtures`) : commencé la veille de la date de référence, terminé
  le lendemain, pour que « En ce moment » ne soit jamais vide. L'évènement principal
  (`EventFixtures`) est à venir : inscriptions, propositions et bénévolat y sont ouverts.
- **Images** : `FixtureImage` les dessine et les écrit sous un nom déterministe. N'écrivez jamais
  dans le stockage autrement : deux chargements doivent donner le même état (`tests/Demo`).
- **Instance** (`InstanceFixtures`) : contact et textes légaux fictifs.
