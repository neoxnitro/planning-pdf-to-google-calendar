# Planning PDF → Google Agenda

Une petite application web en PHP, sans dépendance, qui tourne dans Docker. **Tu envoies le PDF de ton planning de travail, et les horaires arrivent tout seuls dans un Google Agenda dédié.**

Elle est faite pour les plannings exportés en PDF depuis **Peopleware** (« Schedule for … »). Plus besoin de recopier chaque shift à la main : un nouveau PDF suffit, et l'agenda se met à jour, sans doublons.

## Fonctionnalités

- **Glisser-déposer le PDF** dans la page, puis un **aperçu** avant d'écrire quoi que ce soit : chaque ligne peut être cochée ou décochée.
- **Un événement par jour de travail**, du début du premier shift à la fin du dernier, avec un titre au format de ton choix (ex. `✈️/08:00-16:30`). Les lignes `tag (Non-shift)` ne sont pas des shifts et sont ignorées. Le lieu (ex. `Airport`) et le détail des shifts sont repris dans l'événement.
- **Jours sans travail ignorés** : `Day Off` et `Bank Holiday` sont décochés par défaut et ne sont pas ajoutés.
- **Mise à jour intelligente** quand tu renvoies un planning qui couvre la même période :
  - les horaires inchangés ne sont pas touchés ;
  - les nouveaux sont ajoutés, et ceux qui ont disparu du PDF sont supprimés ;
  - les ajouts passent **avant** les suppressions : même si Google renvoie une erreur en cours de route, il ne manque jamais un shift ;
  - les événements que tu crées toi-même à la main dans l'agenda ne sont **jamais** touchés.
- **Cas particuliers gérés** : plusieurs blocs de travail le même jour, shifts de nuit qui finissent le lendemain, mois en anglais, en français ou en néerlandais.
- **Aucune connexion Google à faire** : l'application utilise un compte de service qui n'a accès qu'à ce calendrier.
- Mot de passe optionnel pour protéger la page.

## Comment ça marche

```mermaid
flowchart LR
    A[PDF du planning] -->|pdftotext -layout| B[Texte]
    B -->|ScheduleParser| C[Jours de travail<br/>et jours off]
    C --> D[Aperçu<br/>cases à cocher]
    D -->|GoogleCalendar::sync| E[(Google Agenda<br/>dédié)]
```

1. `pdftotext` (poppler) transforme le PDF en texte en gardant la mise en page des colonnes.
2. `ScheduleParser` découpe le texte jour par jour et classe chaque ligne :
   | Ligne du PDF | Interprétation |
   |---|---|
   | `Airport` | travail : tous les shifts du jour regroupés en **un seul** événement |
   | `AM/MID/PM tag (Non-shift)` | pas un shift : ignoré |
   | `Day Off`, `Bank Holiday` | pas de travail : ignoré (décoché) |
   | autre chose (ex. `Training`) | montré tel quel, coché : à toi de décider |
3. `GoogleCalendar` compare l'agenda au PDF et applique seulement les différences, via l'API Google Calendar (requêtes REST signées avec un JWT, sans bibliothèque externe).

Les événements créés par l'application portent une marque invisible (`extendedProperties.private.source = pdf-import`). C'est elle qui permet de ne jamais toucher aux autres événements de l'agenda.

## Installation

### Prérequis

- Un serveur avec **Docker** et **Docker Compose** (un mini-PC ou un NAS à la maison suffit), accessible en SSH pour le script de déploiement.
- Un compte Google et un calendrier **dédié** à ce planning (Google Agenda → *Autres agendas* → *Créer un agenda*).

### 1. Donner l'accès au calendrier (une seule fois, ~5 min)

L'application n'affiche pas d'écran de connexion Google : Google le refuse pour une adresse locale comme `http://192.168.1.10:4444` (il faut un nom de domaine public). À la place, on utilise un **compte de service**, une sorte de « robot » Google qui n'a le droit de modifier que ce calendrier.

1. Va sur <https://console.cloud.google.com/> et crée un projet (ex. « planning »).
2. Menu **API et services → Bibliothèque** : cherche **Google Calendar API**, puis **Activer**.
3. Menu **IAM et administration → Comptes de service** : **Créer un compte de service** (ex. `planning`), puis Terminer. Aucun rôle n'est nécessaire.
4. Clique sur le compte créé, onglet **Clés** → **Ajouter une clé → Créer une clé → JSON**. Un fichier est téléchargé.
5. Renomme-le en `service-account.json` et place-le dans le dossier `config/` (attention : Windows cache parfois l'extension, le fichier ne doit pas s'appeler `service-account.json.json`).
6. Dans Google Agenda, ouvre les **paramètres du calendrier dédié** → **Partager avec des personnes ou des groupes spécifiques**. Ajoute l'adresse du compte de service (champ `client_email` du JSON, du type `planning@<projet>.iam.gserviceaccount.com`) avec le droit **Modifier les événements**.

> Juste après le partage, Google peut mettre quelques minutes à reconnaître l'accès. L'application réessaie automatiquement dans ce cas.

### 2. Configurer

Copie `.env.example` en `.env` et remplis-le :

| Variable | Rôle | Défaut |
|---|---|---|
| `CALENDAR_ID` | ID du calendrier (*Paramètres → Intégrer l'agenda → ID de l'agenda*) | **obligatoire** |
| `TITLE_FORMAT` | Format du titre : `{start}` et `{end}` sont remplacés par les heures (`✈️/{start}-{end}` → `✈️/08:00-16:30`) | `Travail {start}-{end}` |
| `PORT` | Port de la page web sur le serveur | `4444` |
| `TZ` | Fuseau horaire **du lieu de travail** (nom IANA, ex. `Europe/Paris`) : les heures du PDF sont lues dans ce fuseau | `Europe/Brussels` |
| `APP_PASSWORD` | Si rempli, la page demande ce mot de passe | vide |
| `DEPLOY_TARGET` | Serveur pour `deploy.ps1` (`utilisateur@adresse`) | — |

Le fichier `.env` et le dossier `config/` restent sur ta machine et sur ton serveur : ils sont exclus de Git.

### 3. Déployer

Depuis Windows, en PowerShell :

```powershell
.\deploy.ps1
```

Le script copie l'application, le `.env` et la clé dans `~/planning-calendar` sur le serveur, puis lance `docker compose up -d --build`. Il passe par `sudo` si ton utilisateur n'est pas dans le groupe `docker`.

Ou directement sur le serveur, après y avoir copié le projet, le `.env` et `config/service-account.json` :

```sh
docker compose up -d --build
```

La page est ensuite sur `http://<adresse-du-serveur>:4444`. Le conteneur redémarre tout seul avec la machine.

## Utilisation

1. Ouvre la page et glisse le PDF du planning (ou clique pour le choisir).
2. Vérifie l'aperçu : les jours de travail sont cochés, les jours off décochés.
3. Clique sur **Ajouter au calendrier**. Le résultat s'affiche : ajoutés, supprimés, inchangés.

Quand tu reçois un planning mis à jour, renvoie-le simplement : seules les différences sont appliquées.

## Tests

Le parseur est testé sur un planning fictif qui couvre tous les cas (deux mises en page de `pdftotext`, plusieurs pages, jours off, Bank Holiday, shift de nuit, deux blocs le même jour) :

```sh
php tests/parse_test.php
```

Pour voir ce que l'application lit dans un de tes PDF, sans rien envoyer à Google (`pdftotext` doit être installé ; il l'est déjà dans l'image Docker) :

```sh
php tests/parse_test.php mon-planning.pdf
```

## Structure du projet

```
├── src/
│   ├── index.php               page web : envoi du PDF, aperçu, synchronisation
│   └── lib/
│       ├── ScheduleParser.php  lecture du planning (texte → événements)
│       └── GoogleCalendar.php  client Google Calendar (compte de service, JWT, REST)
├── tests/parse_test.php        tests du parseur
├── config/                     service-account.json (non publié)
├── .env.example                modèle de configuration (copie en .env)
├── Dockerfile                  PHP 8.3 + Apache + poppler-utils
├── docker-compose.yml
└── deploy.ps1                  déploiement sur le serveur via SSH
```

## Limites

- Le parseur est écrit pour la mise en page des exports PDF Peopleware (« Schedule for … », colonnes *Date* / *Schedule*). Un autre format demandera d'adapter `ScheduleParser.php`.
- Le seul libellé de travail reconnu est `Airport`. Pour d'autres postes, ajoute-les dans `ScheduleParser::classify()`.
