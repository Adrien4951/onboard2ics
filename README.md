# onboard2ics : ton emploi du temps OnBoard dans ton téléphone

Tu es à **Centrale Nantes** et tu en as assez d'ouvrir OnBoard pour voir où est ton prochain cours ?
`onboard2ics` récupère **ton** emploi du temps sur OnBoard, le transforme en calendrier `.ics` et le publie sur ton serveur web. Ton iPhone, ton Android, Google Agenda ou Outlook s'abonnent à ce fichier : tes cours apparaissent dans l'application Calendrier et se mettent à jour tout seuls.

- **Ça marche pour n'importe quel étudiant, n'importe quelle classe** : le script se connecte avec *tes* identifiants et lit *ton* planning. Il n'y a rien à adapter à ta formation.
- **Rien à installer** : un seul fichier PHP, qui n'utilise que PHP et cURL (présents chez tous les hébergeurs web).
- **Tourne tout seul** : une tâche planifiée (cron) le relance toutes les heures.
- **Robuste** : si OnBoard est en panne, l'ancien calendrier est conservé, ton téléphone garde le dernier planning valide.

> Projet personnel d'étudiant, **non officiel** et sans lien avec l'École Centrale de Nantes.
> Utilise-le uniquement avec ton propre compte et dans le respect du règlement informatique de l'école.

---

## Sommaire

1. [Comment ça marche](#comment-ça-marche)
2. [Ce qu'il te faut](#ce-quil-te-faut)
3. [Installation sur un hébergement web (cPanel, o2switch, OVH…)](#installation-sur-un-hébergement-web-cpanel)
4. [Installation sur ton propre serveur Linux (VPS, Raspberry Pi…)](#installation-sur-ton-propre-serveur-linux-vps-raspberry-pi)
5. [Premier test](#premier-test)
6. [Lancement automatique toutes les heures](#lancement-automatique-toutes-les-heures)
7. [S'abonner au calendrier](#sabonner-au-calendrier)
8. [Réglages](#réglages-configphp)
9. [Dépannage](#dépannage)
10. [Sécurité et vie privée](#sécurité-et-vie-privée)

---

## Comment ça marche

```
 ┌──────────────┐   1. connexion + lecture   ┌────────────────────────┐
 │   OnBoard    │ ◀──────────────────────── │  onboard2ics.php        │
 │ (site école) │ ────────────────────────▶ │  sur ton serveur        │
 └──────────────┘      cours en JSON         │  (lancé par cron, 1×/h) │
                                             └───────────┬────────────┘
                                                         │ 2. écrit
                                                         ▼
                                             public_html/edt/edt-xxxx.ics
                                                         ▲
                                                         │ 3. abonnement (HTTPS)
                                             ┌───────────┴────────────┐
                                             │ iPhone / Android / PC  │
                                             └────────────────────────┘
```

OnBoard est une application Java (JSF / PrimeFaces). Le script fait exactement ce que ferait ton navigateur :

1. il ouvre la page de connexion et envoie ton identifiant et ton mot de passe ;
2. il trouve la page « Planning », soit dans le menu (même dans les sous-menus chargés à la demande), soit via l'URL que tu lui donnes ;
3. il interroge le calendrier PrimeFaces, par tranches de 4 semaines, pour récupérer les cours ;
4. il écrit un fichier `.ics` standard (RFC 5545) : titre du cours, horaires, salle, détails (enseignant, groupe…).

Le fichier est réécrit d'un coup (écriture atomique) : un téléphone ne télécharge jamais un fichier à moitié écrit.

## Ce qu'il te faut

| Besoin | Détail |
|---|---|
| Un compte OnBoard | Celui de l'école, avec identifiant et mot de passe (pas de double authentification) |
| Un serveur avec **PHP 8.1 ou plus** | Extensions `curl`, `dom`, `mbstring`, `iconv` (activées partout par défaut) |
| Un **dossier web en HTTPS** | Pour que ton téléphone puisse télécharger le `.ics` |
| Des **tâches planifiées (cron)** | Pour relancer le script toutes les heures |

Un hébergement mutualisé à quelques euros par mois (o2switch, OVH, Hostinger, Infomaniak…) suffit. Un VPS ou un Raspberry Pi exposé sur Internet aussi.

> **Pourquoi pas un hébergement gratuit ?** La plupart interdisent les requêtes sortantes ou les crons. Vérifie avant.

## Installation sur un hébergement web (cPanel)

Les noms des menus sont ceux de cPanel (o2switch, Hostinger, etc.). Chez d'autres hébergeurs, cherche les équivalents « Gestionnaire de fichiers » et « Tâches planifiées / Cron ».

Dans les exemples, `MON_LOGIN` est ton identifiant d'hébergement : ton dossier personnel est `/home/MON_LOGIN`. Tu le trouves en haut à droite du cPanel ou dans la colonne d'informations générales.

### 1. Déposer les fichiers

1. Télécharge ce dépôt : bouton vert **Code → Download ZIP**, puis décompresse-le.
2. cPanel → **Gestionnaire de fichiers**. Dans ton dossier personnel (`/home/MON_LOGIN`), crée un dossier **`onboard`**, **à côté de** `public_html` et **pas dedans** : ton mot de passe ne doit pas être accessible depuis le web.
3. Envoie dans `onboard/` les fichiers `onboard2ics.php` et `config.example.php`.

Tu dois obtenir :

```
/home/MON_LOGIN/
├── onboard/                 ← privé, invisible depuis le web
│   ├── onboard2ics.php
│   └── config.php           ← tes identifiants (étape 2)
└── public_html/
    └── edt/                 ← public
        ├── .htaccess
        └── edt-8f3a9c1e7b2d4a6f0e5c.ics   ← créé par le script
```

### 2. Créer ta configuration

1. Dans `onboard/`, copie `config.example.php` en **`config.php`** (clic droit → Copier, ou Renommer).
2. Ouvre `config.php` (clic droit → Modifier) et remplis :
   - `username` / `password` : tes identifiants OnBoard ;
   - `output` : le chemin complet du futur fichier, avec un **code aléatoire** dans le nom. Par exemple :
     `/home/MON_LOGIN/public_html/edt/edt-8f3a9c1e7b2d4a6f0e5c.ics`
     Pour inventer le code, tape n'importe quelle suite de 20 à 30 lettres et chiffres, ou lance dans le Terminal :
     `php -r 'echo bin2hex(random_bytes(12)), PHP_EOL;'`
3. Clic droit sur `config.php` → **Modifier les permissions** → `600` : lecture et écriture pour toi seul.

### 3. Préparer le dossier public

1. Dans `public_html/`, crée le dossier **`edt`**.
2. Envoie-y le fichier [`exemple/.htaccess`](exemple/.htaccess) de ce dépôt. Si ton gestionnaire de fichiers cache les fichiers qui commencent par un point, active « Afficher les fichiers cachés ». Ce fichier :
   - sert le `.ics` avec le bon type (`text/calendar`) ;
   - empêche de lister le contenu du dossier, sinon n'importe qui verrait le nom « secret » du fichier.

> **Tu utilises un sous-domaine ou un autre domaine ?** Remplace `public_html` par le dossier racine de ce domaine (cPanel → **Domaines** l'indique). L'URL publique sera alors `https://ton-domaine/edt/edt-xxxx.ics`.

Passe ensuite au [premier test](#premier-test).

## Installation sur ton propre serveur Linux (VPS, Raspberry Pi…)

Exemple sous Debian/Ubuntu avec Apache ou Nginx déjà en place et un certificat HTTPS (Let's Encrypt).

```bash
# 1. PHP en ligne de commande et ses extensions
sudo apt install php-cli php-curl php-xml php-mbstring

# 2. Le script, dans ton dossier personnel (hors du dossier web)
git clone https://github.com/Adrien4951/onboard2ics.git ~/onboard
cd ~/onboard
cp config.example.php config.php
chmod 600 config.php
nano config.php            # identifiants + 'output'

# 3. Le dossier public, accessible en écriture par ton utilisateur
sudo mkdir -p /var/www/html/edt
sudo chown "$USER" /var/www/html/edt
cp exemple/.htaccess /var/www/html/edt/     # Apache uniquement
```

Dans `config.php`, mets alors par exemple
`'output' => '/var/www/html/edt/edt-8f3a9c1e7b2d4a6f0e5c.ics'`.

**Nginx** ne lit pas les `.htaccess`. Ajoute dans le bloc `server` de ton site :

```nginx
location /edt/ {
    autoindex off;
    types { text/calendar ics; }
    add_header X-Robots-Tag "noindex, nofollow";
}
```

Pour mettre à jour le script plus tard : `cd ~/onboard && git pull`. Ton `config.php` n'est pas touché, il est ignoré par git.

## Premier test

Ouvre un terminal sur le serveur : cPanel → **Terminal**, ou SSH.

```bash
cd ~/onboard
php onboard2ics.php --debug
```

Tu dois voir défiler quelque chose comme :

```
[2026-12-07 16:30:01] Connexion en tant que prenom.nom…
[2026-12-07 16:30:03] Connecté.
[2026-12-07 16:30:05] Composant planning trouvé : form:j_idt123
[2026-12-07 16:30:06]   23/11/2026 → 21/12/2026 : 41 cours
[2026-12-07 16:30:07]   21/12/2026 → 18/01/2027 : 18 cours
…
[2026-12-07 16:30:10] 96 cours récupérés.
[2026-12-07 16:30:10] Calendrier écrit dans /home/MON_LOGIN/public_html/edt/edt-xxxx.ics
```

Vérifie ensuite dans un navigateur que `https://ton-domaine/edt/edt-xxxx.ics` se télécharge.

Le mode `--debug` enregistre chaque page reçue dans un dossier `debug/`. **Ces pages contiennent tes informations personnelles** : supprime le dossier quand tout marche.

```bash
rm -r ~/onboard/debug
```

## Lancement automatique toutes les heures

### Avec cPanel

cPanel → **Tâches Cron** → **Ajouter une nouvelle tâche Cron** :

- **Paramètre courant** : « Une fois par heure » (`0 * * * *`)
- **Commande** :
  ```
  php /home/MON_LOGIN/onboard/onboard2ics.php >> /home/MON_LOGIN/onboard/cron.log 2>&1
  ```

Si le journal indique `php: command not found`, remplace `php` par son chemin complet, souvent `/usr/local/bin/php` ou `/usr/bin/php`.

### Sur ton serveur Linux

```bash
crontab -e
```

et ajoute la ligne :

```
0 * * * * php $HOME/onboard/onboard2ics.php >> $HOME/onboard/cron.log 2>&1
```

Le script refuse de démarrer si une exécution précédente tourne encore : deux crons ne se marchent jamais dessus.
Pour voir ce qui s'est passé : `tail -n 30 ~/onboard/cron.log`.

> Toutes les heures suffit largement. Inutile d'aller plus vite : les téléphones ne relisent pas les abonnements plus souvent, et ça évite de charger les serveurs de l'école.

## S'abonner au calendrier

L'adresse à utiliser est `https://ton-domaine/edt/edt-xxxx.ics`.

### iPhone / iPad

**Réglages → Apps → Calendrier → Comptes de calendrier → Ajouter un compte → Autre → Ajouter un calendrier avec abonnement**, colle l'URL, puis **Suivant → Enregistrer**. Sur les anciennes versions d'iOS, le chemin commence par **Réglages → Calendrier → Comptes**.

Autre méthode : dans l'app **Calendrier**, touche **Calendriers → Ajouter un calendrier → Ajouter un calendrier avec abonnement**. Dans le champ **Compte**, choisis **iCloud** : l'abonnement apparaît alors aussi sur ton Mac et ton iPad.

Pour que l'iPhone vérifie plus souvent : **Comptes → Récupérer les données** → « Toutes les heures » ou « Automatiquement ».

### Android / Google Agenda

Sur un ordinateur, ouvre [calendar.google.com](https://calendar.google.com) → **+** à côté de « Autres agendas » → **À partir de l'URL**, colle l'URL, puis **Ajouter l'agenda**. L'agenda apparaît ensuite sur ton téléphone Android. Google ne le rafraîchit que toutes les quelques heures (ce délai ne dépend pas de toi).

### Outlook

**Ajouter un calendrier → S'abonner à partir du web**, colle l'URL.

### Mac

**Calendrier → Fichier → Nouvel abonnement à un calendrier**, colle l'URL, puis choisis « Toutes les heures ».

## Réglages (`config.php`)

| Clé | Par défaut | Rôle |
|---|---|---|
| `username`, `password` | (obligatoire) | Identifiants OnBoard |
| `output` | (obligatoire) | Chemin absolu du `.ics` à écrire |
| `weeks_back` | `2` | Semaines passées incluses |
| `weeks_ahead` | `12` | Semaines à venir incluses |
| `calendar_name` | `EDT Centrale Nantes` | Nom du calendrier dans l'application |
| `planning_url` | vide | URL directe de ta page planning, si la détection automatique échoue |
| `menu_keywords` | `mon planning`, `planning`, `emploi du temps`, `my schedule`… | Textes de menu essayés pour trouver le planning |
| `location_regex` | `salle`, `amphi`, `room`, `bât`… | Repère la ligne qui contient le lieu du cours |
| `base_url` | `https://onboard.ec-nantes.fr/` | Adresse d'OnBoard |

### Pour un autre étudiant, une autre classe, une autre formation

Le script ne connaît aucune classe : il affiche ce qu'OnBoard montre au compte connecté. Pour un autre étudiant, il suffit donc de **ses** identifiants dans **son** `config.php`. Selon la formation (cycle ingénieur, master, apprentissage…), il peut être utile de :

- **Changer le nom du menu** : si ton menu s'appelle par exemple « Mon emploi du temps » ou « Calendrier des cours », ajoute ce texte en tête de `menu_keywords`.
- **Donner l'URL directe** : si le planning est caché dans un sous-menu inhabituel, colle son URL dans `planning_url`.
- **Changer le repère de salle** : si tes salles s'écrivent autrement (« S120 », « Lab. E », « Visio »…), adapte `location_regex`. Par exemple :
  `'location_regex' => '/\b(salle|amphi\w*|lab\w*|visio|S\d{3})\b/iu'`
- **Changer la période** : `weeks_ahead => 20` pour voir tout le semestre.

**Plusieurs étudiants sur le même serveur ?** Fais un dossier par personne (`onboard-alice/`, `onboard-bob/`), chacun avec son `config.php`, son fichier `.ics` (nom aléatoire différent) et sa ligne cron. Le verrou anti-doublon est propre à chaque dossier.

## Dépannage

Commence toujours par `php onboard2ics.php --debug` et lis le dernier message.

| Message | Cause probable | Solution |
|---|---|---|
| `config.php introuvable` | Fichier pas créé ou mal nommé | Copie `config.example.php` en `config.php` dans le même dossier |
| `Échec de connexion` | Mauvais identifiants, ou compte bloqué | Teste-les sur le site OnBoard ; regarde le « Message du site » affiché |
| `Formulaire de connexion introuvable` | OnBoard passe par une page de connexion centralisée (SSO/CAS) ou en JavaScript | Non pris en charge tel quel : ouvre un ticket avec le contenu de `debug/01-get.html` **anonymisé** |
| `Page planning introuvable` | Menu nommé autrement | Renseigne `planning_url` ou ajoute le nom du menu dans `menu_keywords` |
| `Réponse du planning illisible` | OnBoard a changé de version | Regarde les dernières pages de `debug/`, ouvre un ticket |
| `HTTP 500` sur le planning | Champ caché inattendu | Ouvre un ticket avec le message exact |
| `Impossible d'écrire …` | Dossier inexistant ou sans droit d'écriture | Crée le dossier de `output`, vérifie ses permissions (755) |
| `Une autre exécution est en cours` | Le cron précédent tourne encore | Rien à faire, c'est normal si OnBoard est lent |
| `.ics` en 404 dans le navigateur | Mauvais dossier racine | Compare `output` avec la racine de ton domaine |
| Le téléphone ne se met pas à jour | L'appareil choisit lui-même quand relire | Patiente, ou supprime et refais l'abonnement |

**Après le dépannage, pense à supprimer `debug/`.**

## Sécurité et vie privée

- **Ton mot de passe** est stocké en clair dans `config.php` : c'est le prix de l'automatisation. Garde ce fichier hors du dossier web, en permissions `600`, et ne le partage jamais. `config.php` est dans `.gitignore`, mais vérifie avant tout `git push` d'un fork.
- **Ton emploi du temps révèle où tu es et quand.** Le nom aléatoire du fichier et `Options -Indexes` empêchent de le deviner. Si l'URL fuite (copier-coller dans une conversation, capture d'écran…), change le code dans `output`, supprime l'ancien fichier et refais l'abonnement.
- **Qui télécharge ton calendrier ?** Les journaux d'accès de ton serveur l'indiquent (cPanel → **Visiteurs** ou **Accès bruts**). Les iPhone s'identifient par `iOS/… dataaccessd`, Google par `Google-Calendar-Importer`.
- **Ménage** : supprime `debug/` après chaque utilisation de `--debug`.
- **Charge** : une exécution par heure fait une dizaine de requêtes vers OnBoard, l'équivalent d'une consultation manuelle.

## Licence

[MIT](LICENSE) : libre d'utilisation, de modification et de partage, sans garantie.
