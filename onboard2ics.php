<?php
/**
 * onboard2ics.php — Récupère l'emploi du temps OnBoard (Centrale Nantes) et l'écrit en .ics
 *
 * Usage :  php onboard2ics.php            (exécution normale, pour le cron)
 *          php onboard2ics.php --debug    (affiche chaque étape et sauvegarde les pages dans debug/)
 *
 * Principe : OnBoard est une appli Java JSF/PrimeFaces. Le script
 *   1. ouvre la page de connexion et soumet le formulaire (login + mot de passe),
 *   2. trouve la page « Planning » (lien direct ou élément de menu PrimeFaces),
 *   3. interroge le composant PrimeFaces <p:schedule> en AJAX, comme le ferait le navigateur,
 *      semaine par semaine, pour récupérer les cours en JSON,
 *   4. écrit un fichier .ics auquel l'iPhone peut s'abonner.
 */
declare(strict_types=1);

date_default_timezone_set('Europe/Paris');
const TZ = 'Europe/Paris';

$DEBUG = in_array('--debug', $argv ?? [], true);

/* ------------------------------------------------------------------ config */

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) {
    fail("config.php introuvable : copie config.example.php en config.php et remplis-le.");
}
$cfg = array_merge([
    'base_url'       => 'https://onboard.ec-nantes.fr/',
    'username'       => '',
    'password'       => '',
    'output'         => __DIR__ . '/edt.ics',
    'planning_url'   => '',
    'menu_keywords'  => ['mon planning', 'planning', 'emploi du temps', 'my schedule', 'schedule', 'timetable', 'agenda'],
    'weeks_back'     => 2,
    'weeks_ahead'    => 12,
    'calendar_name'  => 'EDT Centrale Nantes',
    'location_regex' => '/\b(salle|amphi\w*|room|b[âa]t(iment)?)\b/iu',
], require $cfgFile);

if ($cfg['username'] === '' || $cfg['password'] === '') {
    fail("Renseigne username et password dans config.php.");
}

// Un seul run à la fois (si OnBoard est lent, deux crons ne se marchent pas dessus)
$lock = fopen(sys_get_temp_dir() . '/onboard2ics-' . md5(__DIR__) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    logmsg("Une autre exécution est en cours, on s'arrête.");
    exit(0);
}

$debugDir = __DIR__ . '/debug';
if ($DEBUG && !is_dir($debugDir)) {
    mkdir($debugDir, 0700, true);
}

/* -------------------------------------------------------------------- main */

try {
    $http = new Http($DEBUG, $debugDir);

    // 1. Connexion
    [$html, $url] = login($http, $cfg);
    logmsg("Connecté.");

    // 2. Page planning
    [$html, $url, $schedId] = gotoPlanning($http, $cfg, $html, $url);
    logmsg("Composant planning trouvé : $schedId");

    // 3. Récupération des cours
    $events = fetchAllEvents($http, $html, $url, $schedId, (int)$cfg['weeks_back'], (int)$cfg['weeks_ahead']);
    logmsg(count($events) . " cours récupérés.");

    // 4. Écriture du .ics
    $ics = buildIcs($events, $cfg);
    writeAtomic($cfg['output'], $ics);
    logmsg("Calendrier écrit dans " . $cfg['output']);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] ERREUR : ' . $e->getMessage() . "\n");
    fwrite(STDERR, "L'ancien fichier .ics n'a pas été modifié. Relance avec --debug pour voir le détail.\n");
    exit(1);
}

/* ===================================================================== HTTP */

final class Http
{
    private $ch;
    private int $n = 0;

    public function __construct(private bool $debug, private string $debugDir)
    {
        $this->ch = curl_init();
        curl_setopt_array($this->ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_COOKIEFILE     => '',          // cookies gardés en mémoire pendant le run
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0 Safari/537.36',
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_ENCODING       => '',
        ]);
    }

    /** @return array{0:string,1:string} [corps, url finale] */
    public function get(string $url, array $headers = []): array
    {
        curl_setopt($this->ch, CURLOPT_HTTPGET, true);
        return $this->exec($url, $headers, 'GET');
    }

    /** @return array{0:string,1:string} */
    public function post(string $url, array $data, array $headers = []): array
    {
        curl_setopt($this->ch, CURLOPT_POST, true);
        curl_setopt($this->ch, CURLOPT_POSTFIELDS, http_build_query($data, '', '&', PHP_QUERY_RFC1738));
        return $this->exec($url, $headers, 'POST');
    }

    private function exec(string $url, array $headers, string $method): array
    {
        curl_setopt($this->ch, CURLOPT_URL, $url);
        curl_setopt($this->ch, CURLOPT_HTTPHEADER, array_merge(['Accept-Language: fr-FR,fr;q=0.9,en;q=0.5'], $headers));
        $body = curl_exec($this->ch);
        if ($body === false) {
            throw new RuntimeException("Requête $method $url impossible : " . curl_error($this->ch));
        }
        $code  = (int)curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE);
        $final = (string)curl_getinfo($this->ch, CURLINFO_EFFECTIVE_URL);
        $this->n++;
        if ($this->debug) {
            $file = sprintf('%s/%02d-%s.html', $this->debugDir, $this->n, strtolower($method));
            file_put_contents($file, "<!-- $method $url -> $code $final -->\n" . $body);
            logmsg("  $method $url -> HTTP $code ($final) [sauvé: " . basename($file) . "]");
        }
        if ($code >= 400) {
            throw new RuntimeException("$method $url a répondu HTTP $code");
        }
        return [$body, $final];
    }
}

/* ================================================================== Login */

function login(Http $http, array $cfg): array
{
    [$html, $url] = $http->get($cfg['base_url']);
    [$doc, $xp] = dom($html);

    $form = $xp->query("//form[.//input[@type='password']]")->item(0);
    if (!$form) {
        // Peut-être une page intermédiaire (lien « Connexion »)
        foreach ($xp->query('//a[@href]') as $a) {
            if (preg_match('/connexion|login|se connecter/i', $a->textContent . ' ' . $a->getAttribute('href'))) {
                [$html, $url] = $http->get(resolveUrl($url, $a->getAttribute('href')));
                [$doc, $xp] = dom($html);
                $form = $xp->query("//form[.//input[@type='password']]")->item(0);
                break;
            }
        }
    }
    if (!$form) {
        throw new RuntimeException("Formulaire de connexion introuvable sur $url (page chargée en JavaScript ?).");
    }

    $fields = formFields($xp, $form);

    $pwd = $xp->query(".//input[@type='password'][@name]", $form)->item(0);
    $usr = null;
    foreach ($xp->query(".//input[@name]", $form) as $in) {
        $t = strtolower($in->getAttribute('type') ?: 'text');
        if (in_array($t, ['text', 'email'], true)) { $usr = $in; break; }
    }
    if (!$usr) {
        throw new RuntimeException("Champ identifiant introuvable dans le formulaire de connexion.");
    }
    $fields[$usr->getAttribute('name')] = $cfg['username'];
    $fields[$pwd->getAttribute('name')] = $cfg['password'];

    // Bouton de validation (indispensable en JSF : c'est lui qui déclenche l'action)
    $btn = $xp->query(".//button[@name][not(@type) or @type='submit'] | .//input[@type='submit'][@name]", $form)->item(0);
    if ($btn) {
        $name = $btn->getAttribute('name');
        $fields[$name] = $btn->getAttribute('value') !== '' ? $btn->getAttribute('value') : $name;
    }

    $action = resolveUrl($url, $form->getAttribute('action') ?: $url);
    logmsg("Connexion en tant que " . $cfg['username'] . "…");
    [$html2, $url2] = $http->post($action, $fields, ['Referer: ' . $url]);

    if (preg_match('/<input[^>]+type=["\']password["\']/i', $html2)) {
        $msg = '';
        if (preg_match('/class="[^"]*(ui-messages-error|ui-message-error|alert|error)[^"]*"[^>]*>(.*?)<\//si', $html2, $m)) {
            $msg = ' Message du site : ' . trim(html_entity_decode(strip_tags($m[2])));
        }
        throw new RuntimeException("Échec de connexion (toujours sur la page de login)." . $msg);
    }
    return [$html2, $url2];
}

/* =============================================================== Planning */

function findScheduleId(string $html): ?string
{
    $patterns = [
        '/PrimeFaces\.cw\(\s*["\']Schedule["\']\s*,\s*["\'][^"\']*["\']\s*,\s*\{\s*id\s*:\s*["\']([^"\']+)["\']/',
        '/widget\.Schedule\(\s*\{\s*id\s*:\s*["\']([^"\']+)["\']/',
    ];
    foreach ($patterns as $p) {
        if (preg_match($p, $html, $m)) {
            return $m[1];
        }
    }
    return null;
}

function gotoPlanning(Http $http, array $cfg, string $html, string $url): array
{
    if ($id = findScheduleId($html)) {
        return [$html, $url, $id];
    }

    if ($cfg['planning_url'] !== '') {
        [$h, $u] = $http->get(resolveUrl($url, $cfg['planning_url']));
        if ($id = findScheduleId($h)) {
            return [$h, $u, $id];
        }
        logmsg("planning_url ne contient pas de planning PrimeFaces, on cherche dans le menu…");
    }

    $kws = $cfg['menu_keywords'];

    // a) Liens directs du menu correspondant aux mots-clés
    [$doc, $xp] = dom($html);
    $links = [];
    foreach ($xp->query('//a') as $a) {
        if (isSubmenuLink($a)) continue;
        if (kwRank($a, $kws) !== null) $links[] = $a;
    }
    if ($res = tryLinks($http, $xp, sortByKw($links, $kws, false), $url, 6)) {
        return $res;
    }

    // b) Sous-menus chargés à la demande (OnBoard : remoteCommand « chargerSousMenu »)
    $loader = findSubmenuLoader($html);
    if ($loader) {
        foreach ($xp->query('//a') as $a) {
            if (!isSubmenuLink($a) || kwRank($a, $kws) === null) continue;
            $sub = submenuClass($a);
            if (!$sub) continue;
            if ($res = exploreSubmenu($http, $html, $url, $loader, $sub, linkText($a), $kws, 1)) {
                return $res;
            }
        }
    }

    throw new RuntimeException("Page planning introuvable. Ouvre ton planning dans un navigateur, copie l'URL et mets-la dans 'planning_url' (ou ajuste 'menu_keywords').");
}

/** Ouvre un sous-menu via AJAX puis essaie ses entrées (récursif sur 2 niveaux). */
function exploreSubmenu(Http $http, string $html, string $url, array $loader, string $subClass, string $label, array $kws, int $depth): ?array
{
    logmsg("Ouverture du sous-menu « $label »…");
    $fragment = null;
    // L'identifiant envoyé est la classe CSS complète (submenu_123) ; on tente aussi le nombre seul.
    foreach ([$subClass, preg_replace('/^submenu_/', '', $subClass)] as $value) {
        [$fragment, $html] = loadSubmenu($http, $html, $url, $loader, $value);
        if ($fragment !== null) break;
    }
    if ($fragment === null) {
        logmsg("  -> le serveur n'a pas renvoyé le contenu du sous-menu.");
        return null;
    }

    // On injecte le sous-menu reçu dans la page, à l'intérieur du formulaire, pour pouvoir « cliquer » dessus
    $marker = '<div id="onboard2ics-submenu">' . $fragment . '</div>';
    $pos = strpos($html, '</form>', (int)strpos($html, 'id="' . $loader['update'] . '"'));
    $page = $pos === false ? $html . $marker : substr_replace($html, $marker, $pos, 0);

    [$doc, $xp] = dom($page);
    $all = iterator_to_array($xp->query("//div[@id='onboard2ics-submenu']//a"));
    $leaves = array_values(array_filter($all, fn($a) => !isSubmenuLink($a) && linkText($a) !== ''));
    $subs   = array_values(array_filter($all, fn($a) => isSubmenuLink($a) && submenuClass($a) && submenuClass($a) !== $subClass));

    $names = array_map('linkText', array_merge($leaves, $subs));
    logmsg("  Entrées trouvées : " . ($names ? implode(' | ', array_unique($names)) : '(aucune)'));

    if ($res = tryLinks($http, $xp, sortByKw($leaves, $kws, true), $url, 8)) {
        return $res;
    }
    if ($depth < 2) {
        foreach (sortByKw($subs, $kws, true) as $a) {
            if ($res = exploreSubmenu($http, $page, $url, $loader, submenuClass($a), linkText($a), $kws, $depth + 1)) {
                return $res;
            }
        }
    }
    return null;
}

/**
 * Appelle le p:remoteCommand qui charge un sous-menu.
 * @return array{0:?string,1:string} [HTML du sous-menu ou null, page avec ViewState à jour]
 */
function loadSubmenu(Http $http, string $html, string $url, array $loader, string $value): array
{
    [$doc, $xp] = dom($html);
    $form = byId($xp, $loader['form']);
    if (!$form) return [null, $html];
    $fields = formFields($xp, $form);
    $pfx = facesPrefix($fields);
    $src = $loader['source'];
    $data = $fields + [
        "$pfx.partial.ajax"    => 'true',
        "$pfx.source"          => $src,
        "$pfx.partial.execute" => $loader['process'],
        "$pfx.partial.render"  => $loader['update'],
        $src                   => $src,
        $loader['param']       => $value,
    ];
    [$body] = $http->post(resolveUrl($url, $form->getAttribute('action') ?: $url), $data, [
        'Faces-Request: partial/ajax',
        'X-Requested-With: XMLHttpRequest',
        'Accept: application/xml, text/xml, */*; q=0.01',
        'Referer: ' . $url,
    ]);
    // ViewState éventuellement renouvelé
    if (preg_match('/<update id="[^"]*ViewState[^"]*">(.*?)<\/update>/s', $body, $vs)) {
        $new = htmlspecialchars(cdata($vs[1]), ENT_QUOTES);
        $html = preg_replace('/(name="(?:javax|jakarta)\.faces\.ViewState"[^>]*value=")[^"]*"/', '${1}' . $new . '"', $html);
    }
    if (str_contains($body, '<error>')) return [null, $html];
    if (!preg_match('/<update id="' . preg_quote($loader['update'], '/') . '">(.*?)<\/update>/s', $body, $m)) {
        return [null, $html];
    }
    $fragment = cdata($m[1]);
    return [str_contains($fragment, '<a') ? $fragment : null, $html];
}

/** Repère la fonction JS chargerSousMenu (p:remoteCommand) et le nom du paramètre envoyé. */
function findSubmenuLoader(string $html): ?array
{
    if (!preg_match('/chargerSousMenu\s*=\s*function\s*\(\)\s*\{\s*PrimeFaces\.ab\(\{(.*?)\}\s*\)\s*;?\s*\}/s', $html, $m)) {
        return null;
    }
    $cfg = $m[1];
    $get = fn($k) => preg_match('/\b' . $k . '\s*:\s*"([^"]+)"/', $cfg, $x) ? $x[1] : null;
    $source = $get('s');
    if (!$source) return null;
    $param = preg_match("/chargerSousMenu\(\s*\[\s*\{\s*name\s*:\s*['\"]([^'\"]+)['\"]/", $html, $p)
        ? $p[1] : 'webscolaapp.Sidebar.ID_SUBMENU';
    return [
        'source'  => $source,
        'form'    => $get('f') ?? 'form',
        'process' => $get('p') ?? $source,
        'update'  => $get('u') ?? 'form:sidebar',
        'param'   => $param,
    ];
}

function tryLinks(Http $http, DOMXPath $xp, array $links, string $url, int $max): ?array
{
    $tried = 0;
    foreach ($links as $a) {
        if ($tried++ >= $max) break;
        logmsg("Essai du lien « " . linkText($a) . " »…");
        try {
            $res = activateLink($http, $xp, $a, $url);
        } catch (Throwable $e) {
            logmsg("  -> échec : " . $e->getMessage());
            continue;
        }
        if (!$res) {
            logmsg("  -> lien non reconnu, ignoré.");
            continue;
        }
        if ($id = findScheduleId($res[0])) {
            return [$res[0], $res[1], $id];
        }
        logmsg("  -> pas de planning sur cette page.");
    }
    return null;
}

/** Trie par pertinence ; si $keepOthers, les liens sans mot-clé sont gardés en fin de liste. */
function sortByKw(array $links, array $kws, bool $keepOthers): array
{
    $ranked = [];
    foreach ($links as $i => $a) {
        $r = kwRank($a, $kws);
        if ($r === null && !$keepOthers) continue;
        $ranked[] = [$r ?? 1000, $i, $a];
    }
    usort($ranked, fn($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
    return array_column($ranked, 2);
}

function kwRank(DOMElement $a, array $kws): ?int
{
    $text = norm($a->textContent . ' ' . $a->getAttribute('title'));
    if ($text === '') return null;
    foreach ($kws as $rank => $kw) {
        if (str_contains($text, norm($kw))) return $rank;
    }
    return null;
}

function isSubmenuLink(DOMElement $a): bool
{
    return str_contains(' ' . $a->getAttribute('class') . ' ', ' ui-submenu-link ');
}

function submenuClass(DOMElement $a): ?string
{
    $li = $a->parentNode;
    while ($li instanceof DOMElement && strtolower($li->nodeName) !== 'li') $li = $li->parentNode;
    if ($li instanceof DOMElement && preg_match('/\bsubmenu_\d+\b/', $li->getAttribute('class'), $m)) {
        return $m[0];
    }
    return null;
}

function linkText(DOMElement $a): string
{
    return trim(preg_replace('/\s+/u', ' ', $a->textContent));
}

/** Reproduit le clic sur un lien JSF/PrimeFaces. */
function activateLink(Http $http, DOMXPath $xp, DOMElement $a, string $pageUrl): ?array
{
    $onclick = $a->getAttribute('onclick');
    $href    = $a->getAttribute('href');

    // a) PrimeFaces non-AJAX : PrimeFaces.addSubmitParam('form',{'a':'b'}).submit('form')
    // b) Mojarra : mojarra.jsfcljs(document.getElementById('form'),{'a':'a'},'')
    if (preg_match("/addSubmitParam\(\s*['\"]([^'\"]+)['\"]\s*,\s*\{(.*?)\}\s*\)/s", $onclick, $m)
        || preg_match("/jsfcljs\(\s*document\.getElementById\(\s*['\"]([^'\"]+)['\"]\s*\)\s*,\s*\{(.*?)\}/s", $onclick, $m)) {
        $form = byId($xp, $m[1]);
        if (!$form) return null;
        $fields = formFields($xp, $form);
        preg_match_all("/['\"]([^'\"]+)['\"]\s*:\s*['\"]([^'\"]*)['\"]/", $m[2], $pairs, PREG_SET_ORDER);
        foreach ($pairs as $p) $fields[$p[1]] = $p[2];
        return $http->post(resolveUrl($pageUrl, $form->getAttribute('action') ?: $pageUrl), $fields, ['Referer: ' . $pageUrl]);
    }

    // c) PrimeFaces AJAX : PrimeFaces.ab({s:"form:item",f:"form",...})
    if (preg_match('/PrimeFaces\.ab\(\s*\{(.*?)\}\s*\)/s', $onclick, $m)) {
        preg_match('/\bs\s*:\s*["\']([^"\']+)["\']/', $m[1], $s);
        preg_match('/\bf\s*:\s*["\']([^"\']+)["\']/', $m[1], $f);
        $src  = $s[1] ?? $a->getAttribute('id');
        $form = isset($f[1]) ? byId($xp, $f[1]) : ancestorForm($xp, $a);
        if (!$form || !$src) return null;
        $fields = formFields($xp, $form);
        $pfx = facesPrefix($fields);
        $fields += [
            "$pfx.partial.ajax"    => 'true',
            "$pfx.source"          => $src,
            "$pfx.partial.execute" => '@all',
            "$pfx.partial.render"  => '@all',
            $src                   => $src,
        ];
        [$body, $u] = $http->post(
            resolveUrl($pageUrl, $form->getAttribute('action') ?: $pageUrl),
            $fields,
            ['Faces-Request: partial/ajax', 'X-Requested-With: XMLHttpRequest', 'Referer: ' . $pageUrl]
        );
        if (preg_match('/<redirect\s+url="([^"]+)"/', $body, $r)) {
            return $http->get(resolveUrl($pageUrl, html_entity_decode($r[1])));
        }
        if (preg_match('/<update id="[^"]*ViewRoot[^"]*">(.*?)<\/update>/s', $body, $r)) {
            return [cdata($r[1]), $u];
        }
        return [$body, $u];
    }

    // d) Lien classique
    if ($href !== '' && $href[0] !== '#' && !str_starts_with(strtolower($href), 'javascript:')) {
        return $http->get(resolveUrl($pageUrl, $href), ['Referer: ' . $pageUrl]);
    }
    return null;
}

/* ================================================================= Events */

function fetchAllEvents(Http $http, string $html, string $url, string $schedId, int $weeksBack, int $weeksAhead): array
{
    [$doc, $xp] = dom($html);
    $target = byId($xp, $schedId);
    $form = $target ? ancestorForm($xp, $target) : null;
    if (!$form && ($p = strrpos($schedId, ':')) !== false) {
        $form = byId($xp, substr($schedId, 0, $p));
    }
    if (!$form) {
        throw new RuntimeException("Formulaire englobant le planning ($schedId) introuvable.");
    }
    $fields = formFields($xp, $form);
    $action = resolveUrl($url, $form->getAttribute('action') ?: $url);
    $pfx    = facesPrefix($fields);

    // OnBoard remplit en JS un champ caché avec le décalage horaire du navigateur
    // ($('#form\:offsetFuseauNavigateur').val(moment().zone() * 60000)) ; vide, le serveur plante (HTTP 500).
    // moment().zone() = minutes à ajouter à l'heure locale pour obtenir UTC (-120 à Paris l'été).
    $offsetMs = (string)(-(new DateTimeImmutable('now', new DateTimeZone(TZ)))->getOffset() * 1000);
    foreach (array_keys($fields) as $k) {
        if (preg_match('/offsetFuseau|timezoneOffset|fuseau/i', $k) && $fields[$k] === '') {
            $fields[$k] = $offsetMs;
        }
    }

    $start =(new DateTimeImmutable('monday this week', new DateTimeZone(TZ)))->modify("-$weeksBack weeks");
    $end   = $start->modify('+' . ($weeksBack + $weeksAhead) . ' weeks');

    // PrimeFaces envoie les bornes en millisecondes (≤ v9) ou en ISO (versions récentes) : on teste.
    $formats = [
        'ms'  => fn(DateTimeImmutable $d) => (string)($d->getTimestamp() * 1000),
        'iso' => fn(DateTimeImmutable $d) => $d->format('Y-m-d\TH:i:s'),
        'isoz'=> fn(DateTimeImmutable $d) => $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'),
    ];
    $fmtKey = null;

    $all = [];
    for ($from = $start; $from < $end; $from = $from->modify('+4 weeks')) {
        $to = min($from->modify('+4 weeks'), $end);
        $events = null;
        foreach ($fmtKey ? [$fmtKey] : array_keys($formats) as $k) {
            $data = $fields + [
                "$pfx.partial.ajax"    => 'true',
                "$pfx.source"          => $schedId,
                "$pfx.partial.execute" => $schedId,
                "$pfx.partial.render"  => $schedId,
                $schedId               => $schedId,
                $schedId . '_start'    => $formats[$k]($from),
                $schedId . '_end'      => $formats[$k]($to),
            ];
            try {
                [$body] = $http->post($action, $data, [
                    'Faces-Request: partial/ajax',
                    'X-Requested-With: XMLHttpRequest',
                    'Accept: application/xml, text/xml, */*; q=0.01',
                    'Referer: ' . $url,
                ]);
            } catch (RuntimeException $e) {
                $lastError = $e->getMessage();
                logmsg("  format de date « $k » refusé (" . $e->getMessage() . ")");
                continue;
            }
            // Mettre à jour le ViewState s'il a changé
            if (preg_match('/<update id="[^"]*ViewState[^"]*">(.*?)<\/update>/s', $body, $vs)) {
                foreach (array_keys($fields) as $key) {
                    if (str_ends_with($key, 'ViewState')) $fields[$key] = cdata($vs[1]);
                }
            }
            $events = parseScheduleResponse($body, $schedId);
            if ($events !== null) { $fmtKey = $k; break; }
        }
        if ($events === null) {
            throw new RuntimeException("Réponse du planning illisible pour la période " . $from->format('d/m') . "–" . $to->format('d/m') . "." . (isset($lastError) ? " Dernière erreur : $lastError" : ''));
        }
        logmsg(sprintf("  %s → %s : %d cours", $from->format('d/m/Y'), $to->format('d/m/Y'), count($events)));
        $all = array_merge($all, $events);
    }

    // Dédoublonnage (un cours à cheval sur deux tranches revient deux fois)
    $uniq = [];
    foreach ($all as $e) {
        $uniq[$e['uid']] = $e;
    }
    usort($uniq, fn($a, $b) => $a['start'] <=> $b['start']);
    return array_values($uniq);
}

/** @return array<int,array>|null  null = réponse non reconnue */
function parseScheduleResponse(string $body, string $schedId): ?array
{
    if (str_contains($body, '<error>')) return null;
    if (!preg_match('/<update id="' . preg_quote($schedId, '/') . '">(.*?)<\/update>/s', $body, $m)) return null;
    $json = json_decode(cdata($m[1]), true);
    if (!is_array($json) || !isset($json['events']) || !is_array($json['events'])) return null;

    $out = [];
    foreach ($json['events'] as $ev) {
        $start = parseDate($ev['start'] ?? null);
        $end   = parseDate($ev['end'] ?? null) ?? $start;
        if (!$start) continue;

        $raw   = (string)($ev['title'] ?? '');
        $lines = htmlLines($raw);
        $extra = htmlLines((string)($ev['description'] ?? ''));
        $summary = $lines[0] ?? 'Cours';
        $details = array_values(array_unique(array_merge(array_slice($lines, 1), $extra)));

        $out[] = [
            'uid'         => md5($summary . '|' . $start->format('c') . '|' . $end->format('c')) . '@onboard-ecn',
            'summary'     => $summary,
            'details'     => $details,
            'start'       => $start,
            'end'         => $end,
            'allDay'      => !empty($ev['allDay']),
        ];
    }
    return $out;
}

function parseDate($v): ?DateTimeImmutable
{
    if ($v === null || $v === '') return null;
    $tz = new DateTimeZone(TZ);
    if (is_int($v) || is_float($v) || ctype_digit((string)$v)) {
        return (new DateTimeImmutable('@' . intdiv((int)$v, 1000)))->setTimezone($tz);
    }
    try {
        return (new DateTimeImmutable((string)$v, $tz))->setTimezone($tz);
    } catch (Throwable) {
        return null;
    }
}

function htmlLines(string $s): array
{
    $s = preg_replace('/<br\s*\/?>|<\/(p|div|li)>/i', "\n", $s);
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = array_map(fn($l) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), preg_split('/\R/u', $s));
    return array_values(array_filter($lines, fn($l) => $l !== '' && $l !== '-'));
}

/* ==================================================================== ICS */

function buildIcs(array $events, array $cfg): string
{
    $now = gmdate('Ymd\THis\Z');
    $L = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//onboard2ics//Centrale Nantes//FR',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'X-WR-CALNAME:' . icsText($cfg['calendar_name']),
        'X-WR-TIMEZONE:' . TZ,
        'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
        'X-PUBLISHED-TTL:PT1H',
    ];
    foreach ($events as $e) {
        $loc = '';
        foreach ($e['details'] as $d) {
            if (@preg_match($cfg['location_regex'], $d)) { $loc = $d; break; }
        }
        $L[] = 'BEGIN:VEVENT';
        $L[] = 'UID:' . $e['uid'];
        $L[] = 'DTSTAMP:' . $now;
        if ($e['allDay']) {
            $L[] = 'DTSTART;VALUE=DATE:' . $e['start']->format('Ymd');
            $endDay = $e['end'] > $e['start'] ? $e['end'] : $e['start']->modify('+1 day');
            $L[] = 'DTEND;VALUE=DATE:' . $endDay->format('Ymd');
        } else {
            $L[] = 'DTSTART:' . utc($e['start']);
            $L[] = 'DTEND:' . utc($e['end'] > $e['start'] ? $e['end'] : $e['start']->modify('+1 hour'));
        }
        $L[] = 'SUMMARY:' . icsText($e['summary']);
        if ($loc !== '')        $L[] = 'LOCATION:' . icsText($loc);
        if ($e['details'])      $L[] = 'DESCRIPTION:' . icsText(implode("\n", $e['details']));
        $L[] = 'END:VEVENT';
    }
    $L[] = 'END:VCALENDAR';
    return implode("\r\n", array_map('icsFold', $L)) . "\r\n";
}

function utc(DateTimeImmutable $d): string
{
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
}

function icsText(string $s): string
{
    return str_replace(["\\", ';', ',', "\r\n", "\n"], ["\\\\", '\;', '\,', '\n', '\n'], $s);
}

/** Coupe les lignes à 75 octets sans casser un caractère UTF-8 (RFC 5545). */
function icsFold(string $line): string
{
    if (strlen($line) <= 75) return $line;
    $out = [];
    $first = true;
    while ($line !== '') {
        $max = $first ? 75 : 74;
        $chunk = mb_strcut($line, 0, $max, 'UTF-8');
        $out[] = ($first ? '' : ' ') . $chunk;
        $line = substr($line, strlen($chunk));
        $first = false;
    }
    return implode("\r\n", $out);
}

function writeAtomic(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException("Impossible de créer le dossier $dir");
    }
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $content) === false || !rename($tmp, $path)) {
        throw new RuntimeException("Impossible d'écrire $path");
    }
    @chmod($path, 0644);
}

/* ================================================================ Helpers */

function dom(string $html): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    return [$doc, new DOMXPath($doc)];
}

function byId(DOMXPath $xp, string $id): ?DOMElement
{
    $q = $xp->query('//*[@id=' . xpathLiteral($id) . ']');
    return $q->length ? $q->item(0) : null;
}

function ancestorForm(DOMXPath $xp, DOMElement $el): ?DOMElement
{
    $q = $xp->query('ancestor::form[1]', $el);
    return $q->length ? $q->item(0) : null;
}

function xpathLiteral(string $s): string
{
    if (!str_contains($s, "'")) return "'$s'";
    return 'concat(' . implode(", \"'\", ", array_map(fn($p) => "'$p'", explode("'", $s))) . ')';
}

/** Champs d'un formulaire tels que le navigateur les enverrait (hors boutons). */
function formFields(DOMXPath $xp, DOMElement $form): array
{
    $f = [];
    foreach ($xp->query('.//input[@name]', $form) as $in) {
        $type = strtolower($in->getAttribute('type') ?: 'text');
        if (in_array($type, ['submit', 'button', 'image', 'reset', 'file'], true)) continue;
        if (in_array($type, ['checkbox', 'radio'], true) && !$in->hasAttribute('checked')) continue;
        $f[$in->getAttribute('name')] = $in->getAttribute('value');
    }
    foreach ($xp->query('.//select[@name]', $form) as $sel) {
        $opt = $xp->query('.//option[@selected]', $sel)->item(0) ?? $xp->query('.//option', $sel)->item(0);
        if ($opt) $f[$sel->getAttribute('name')] = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
    }
    foreach ($xp->query('.//textarea[@name]', $form) as $ta) {
        $f[$ta->getAttribute('name')] = $ta->textContent;
    }
    return $f;
}

function facesPrefix(array $fields): string
{
    foreach (array_keys($fields) as $k) {
        if (str_starts_with($k, 'jakarta.faces.')) return 'jakarta.faces';
    }
    return 'javax.faces';
}

function cdata(string $s): string
{
    return preg_replace('/<!\[CDATA\[|\]\]>/', '', $s);
}

function resolveUrl(string $base, string $rel): string
{
    $rel = html_entity_decode($rel);
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $p = parse_url($base);
    $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($rel, '//')) return $p['scheme'] . ':' . $rel;
    if (str_starts_with($rel, '/'))  return $root . $rel;
    if (str_starts_with($rel, '?'))  return $root . ($p['path'] ?? '/') . $rel;
    $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
    $path = $dir . $rel;
    // normalise ./ et ../
    $parts = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg === '..') array_pop($parts);
        elseif ($seg !== '.') $parts[] = $seg;
    }
    return $root . implode('/', $parts);
}

function norm(string $s): string
{
    $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)), 'UTF-8');
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    return $t !== false ? $t : $s;
}

function logmsg(string $m): void
{
    echo '[' . date('Y-m-d H:i:s') . "] $m\n";
}

function fail(string $m): never
{
    fwrite(STDERR, "ERREUR : $m\n");
    exit(1);
}
