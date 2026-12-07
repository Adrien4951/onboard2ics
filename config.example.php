<?php
/*
 * Configuration de onboard2ics
 *
 * 1. Copie ce fichier en config.php (dans le même dossier que onboard2ics.php).
 * 2. Remplis tes identifiants et le chemin de sortie.
 * 3. Protège-le :  chmod 600 config.php
 *
 * config.php contient ton mot de passe : garde-le HORS du dossier web (public_html, www…)
 * et ne le mets jamais dans git (il est déjà listé dans .gitignore).
 */

return [
    // --- Obligatoire ------------------------------------------------------

    // Tes identifiants OnBoard, les mêmes que sur le site.
    'username' => 'prenom.nom',
    'password' => 'mot-de-passe',

    // Chemin ABSOLU du fichier .ics à écrire. Il doit être dans le dossier web
    // pour que ton téléphone puisse le télécharger.
    // Mets un code aléatoire dans le nom : quiconque connaît l'URL voit où tu es et quand.
    // Pour générer un code :  php -r 'echo bin2hex(random_bytes(12)), PHP_EOL;'
    'output' => '/home/MON_LOGIN/public_html/edt/edt-REMPLACE_PAR_UN_CODE_ALEATOIRE.ics',

    // --- Facultatif -------------------------------------------------------

    // Période récupérée autour de la semaine en cours.
    'weeks_back'  => 2,
    'weeks_ahead' => 12,

    // Nom du calendrier affiché dans l'application Calendrier.
    'calendar_name' => 'EDT Centrale Nantes',

    // Si le script ne trouve pas tout seul la page planning (message « Page planning
    // introuvable »), ouvre ton planning OnBoard dans un navigateur, copie l'URL de la
    // page et colle-la ici.
    'planning_url' => '',

    // Textes des menus OnBoard essayés pour atteindre le planning, par priorité.
    // Utile si ton menu s'appelle autrement (selon la formation ou la langue de l'interface).
    // 'menu_keywords' => ['mon planning', 'planning', 'emploi du temps', 'my schedule', 'schedule'],

    // Expression régulière qui repère la ligne « salle » dans le détail d'un cours,
    // pour remplir le champ Lieu de l'événement.
    // 'location_regex' => '/\b(salle|amphi\w*|room|b[âa]t(iment)?)\b/iu',

    // Adresse d'OnBoard (à changer seulement si l'école déplace le site).
    // 'base_url' => 'https://onboard.ec-nantes.fr/',
];
