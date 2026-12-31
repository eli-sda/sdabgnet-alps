<?php
require_once __DIR__ . '/constants.php';

// If ?spa=1 is present, remove it from the URL (for clean navigation), serve SPA (index.html) and stop execution
if (isset($_GET['spa'])) {
    // Remove spa=1 from the URL using JS (if possible)
?>
    <script>
        if (window.history && window.location) {
            const url = new URL(window.location.href);
            url.searchParams.delete("spa");
            window.history.replaceState({}, "", url.pathname + url.search + url.hash);
        }
    </script>
<?php
    readfile(__DIR__ . '/index.html');
    exit;
}

// Bot/crawler detection (Viber is not detected)
function isBot()
{
    $ua = strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
    return preg_match('/bot|crawl|slurp|spider|facebook|twitter|vk|telegram|whatsapp|discord|linkedin|pinterest|google|bing|yandex|duckduckgo|viber/', $ua);
}

// If not a bot and no ?spa=1, reload with ?spa=1 using JS
if (!isBot()) {
    // Browsers will execute JS, but Viber and other bots will not and will show the HTML with meta tags
    // This ensures that the SPA is loaded correctly in browsers
?>
    <script>
        if (!/[?&]spa=1/.test(window.location.search)) {
            var url = new URL(window.location.href);
            url.searchParams.set('spa', '1');
            window.location.replace(url.toString());
        }
    </script>
<?php
}

/** This page generates HTML for preview in social media
 *  and redirects in browsers to index.html - the React app
 */
// Enable debugging if "debug" parameter is set
$debug = isset($_GET['debug']) && $_GET['debug'] == '1';

// Example URL with debug (load the page with clear cache!): https://new.sdabg.net/church_life/lesson/25/2/9?debug=1


$siteName = 'Адвентната българска мреж@';
$defTitle = 'Адвентната българска мреж@';
$defDescription = 'Адвентната българска мрежа - Християнски портал на Църквата на адвентистите от седмия ден, място където да намерите книги, аудио, видео и други ресурси и адвентни сайтове, да споделите вярата си.';
$defImage = "$site/img/sdabg.net-map-logo.webp";

$path = htmlspecialchars($_GET['path'] ?? '/');
if ($debug) echo "<b>path:</b> {$path}<br>";
$searchPath = $path;
// For SS lesson the path is by year and quarter (like /church_life/lesson-cq/2023/1) 
// When the path is like /church_life/lesson-cq/2023/1/12
if (preg_match('#(/church_life/lesson(?:-cq|-cc)?/\d+/\d+)/\d+$#', $path, $matches)) {
    $searchPath = $matches[1];
}
if ($debug) echo "<b>searchPath:</b> {$searchPath}<br>";

// Matches: /church_life/lesson, /church_life/lesson/, /church_life/lesson/2026/1, /church_life/lesson/26/1/3
//          /church_life/lesson-cq/2025/2, /church_life/lesson-cc
$isLessonPath = (bool)preg_match('#/church_life/lesson(?:-cq|-cc)?(/|$)#', $path);

// Skip Sanity for lesson pages – data comes from ss-meta.json
$page = [];
if (!$isLessonPath) {

    // Construct the Sanity API query
    $sanityQuery = '*[_type == "page" && path.current == "' . addslashes($searchPath) . '"][0]{
    title,
    "path": path.current,
    description,
    keyWords,
    "imageUrl": headerImage.asset->url,
    "imageWidth": headerImage.asset->metadata.dimensions.width,
    "imageHeight": headerImage.asset->metadata.dimensions.height
}';
    $sanityUrl = 'https://tw3a1q78.apicdn.sanity.io/v2025-04-21/data/query/production?query=' . urlencode($sanityQuery);

    $response = @file_get_contents($sanityUrl);
    if ($response === false) {
        error_log("Failed to fetch data from Sanity API: $sanityUrl");
    } else {
        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log("JSON decode error: " . json_last_error_msg());
        } else {
            $page = $data['result'] ?? [];
            if (empty($page)) {
                error_log("No data found for path: $path");
            }
        }
    }
}

// Extract dynamic data or use defaults
// Use default title if missing or blank (including only whitespace)
$title = ($page['title'] && trim($page['title']) !== '') ? $page['title'] : $defTitle;
$description = $page['description'] ?? $defDescription;
$keywords = !empty($page['keyWords']) ? implode(', ', $page['keyWords']) : '';
if ($isLessonPath) {
    $keywords = 'съботно училище, уроци';
}
$imageUrl = $page['imageUrl'] ?? $defImage;
$imageWidth = $page['imageWidth'] ?? 1200;
$imageHeight = $page['imageHeight'] ?? 630;
$ogUrl = $site . $path;
$canonicalUrl = $canonicalSite . $path;
if ($isLessonPath) {
    // Common definitions for all lesson paths
    $lessonTypeBucket = ['lesson' => 'adult', 'lesson-cq' => 'cq', 'lesson-cc' => 'cc'];
    $lessonTypeLabel  = ['lesson' => 'възрастни', 'lesson-cq' => 'младежи', 'lesson-cc' => 'юноши'];
    preg_match('#/church_life/(lesson(?:-cq|-cc)?)#', $path, $lm);
    $lessonType = $lm[1] ?? 'lesson';
    $bucket     = $lessonTypeBucket[$lessonType] ?? 'adult';
    $audience   = $lessonTypeLabel[$lessonType] ?? 'възрастни';

    $ssMetaFile = __DIR__ . '/json/ss-meta.json';
    $ssMeta = null;
    if (file_exists($ssMetaFile)) {
        $raw = @file_get_contents($ssMetaFile);
        if ($raw) $ssMeta = json_decode($raw, true);
    }

    if (preg_match('#^/church_life/(lesson(?:-cq|-cc)?)/?$#', $path)) {
        // Root lesson page – no year/quarter – use current quarter
        $timezone = new DateTimeZone('Europe/Sofia');
        $now = new DateTimeImmutable('now', $timezone);
        $currentDate = $now->setTime(0, 0);

        $currentKey = null;
        $quarterData = null;
        $quarterKeys = array_keys($ssMeta[$bucket] ?? []);
        rsort($quarterKeys);

        foreach ($quarterKeys as $quarterKey) {
            $candidate = $ssMeta[$bucket][$quarterKey];
            foreach ($candidate['lessons'] ?? [] as $lesson) {
                $start = DateTimeImmutable::createFromFormat(
                    '!d/m/Y',
                    $lesson['start_date'] ?? '',
                    $timezone
                );
                $end = DateTimeImmutable::createFromFormat(
                    '!d/m/Y',
                    $lesson['end_date'] ?? '',
                    $timezone
                );

                if ($start && $end && $currentDate >= $start && $currentDate <= $end) {
                    $currentKey = $quarterKey;
                    $quarterData = $candidate;
                    break 2;
                }
            }
        }

        // Fallback for incomplete lesson metadata
        if (!$quarterData) {
            $currentYear = (int)$now->format('Y');
            $currentQuarter = (int)ceil((int)$now->format('n') / 3);
            $currentKey = $currentYear . '_' . str_pad($currentQuarter, 2, '0', STR_PAD_LEFT);
            $quarterData = $ssMeta[$bucket][$currentKey] ?? null;
        }
        $landscapeCover = $quarterData['landscape_cover'] ?? '';
        $imageUrl    = $landscapeCover ? ($site . $landscapeCover) : ($quarterData['cover'] ?? $defImage);
        $title       = 'Съботно училище за ' . $audience;
        $description = 'Съботно-училищен урок за ' . $audience . ' за текущата седмица';
    } elseif (preg_match('#/church_life/(lesson(?:-cq|-cc)?)/(\d+)/(\d+)(?:/(\d+))?#', $path, $lessonMatches)) {
        // Specific quarter/lesson page
        $lessonYear    = (int)$lessonMatches[2];
        $lessonQuarter = (int)$lessonMatches[3];
        $lessonNumber  = isset($lessonMatches[4]) ? (int)$lessonMatches[4] : null;
        if ($lessonYear <= 99) $lessonYear += 2000;

        $quarterKey  = $lessonYear . '_' . str_pad($lessonQuarter, 2, '0', STR_PAD_LEFT);
        $quarterData = $ssMeta[$bucket][$quarterKey] ?? null;

        if (!$quarterData) {
            http_response_code(404);
            echo '<h1>404 – Страницата не е намерена</h1>';
            exit;
        }

        $quarterTitle = $quarterData['title'] ?? '';
        $humanDate    = $quarterData['human_date'] ?? '';
        $lessonTitle  = '';

        if ($lessonNumber !== null && !empty($quarterData['lessons'])) {
            foreach ($quarterData['lessons'] as $lesson) {
                if ((int)($lesson['id'] ?? 0) === $lessonNumber) {
                    $lessonTitle = $lesson['title'] ?? '';
                    break;
                }
            }
        }

        $landscapeCover = $quarterData['landscape_cover'] ?? '';
        $imageUrl = $landscapeCover ? ($site . $landscapeCover) : ($quarterData['cover'] ?? $defImage);

        if ($lessonTitle) {
            $title       = 'СУ урок № ' . $lessonNumber . ' ' . $lessonTitle;
            $description = 'Съботно-училищен урок за ' . $audience
                . ' от тримесечието "' . $quarterTitle . '"'
                . ($humanDate ? ' (' . $humanDate . ')' : '');
        } else {
            $title       = $quarterTitle;
            $description = 'Съботно-училищни уроци за ' . $audience
                . ' — ' . $quarterTitle
                . ($humanDate ? ' (' . $humanDate . ')' : '');
        }
    }
}

// Section-specific title prefixes

// Add 'Обяви' to the title if path starts with '/adver/' and not already present
if (strpos($path, '/adver/') === 0 && mb_stripos($title, 'Обяви') === false) {
    $title = 'Обяви > ' . $title;
}

if (strpos($path, '/health/') === 0 && mb_stripos($title, 'Здраве') === false) {
    $title = 'Здраве > ' . $title;
}
if (strpos($path, '/info/') === 0 && mb_stripos($title, 'БГ Справочник') === false) {
    $title = 'БГ Справочник > ' . $title;
}

if (strpos($path, '/resources/') === 0 && mb_stripos($title, 'Ресурси') === false) {
    $title = 'Ресурси > ' . $title;
}

// Build the full URL with query parameters (excluding 'path' and 'spa' parameters)
if (!empty($_SERVER['QUERY_STRING'])) {
    parse_str($_SERVER['QUERY_STRING'], $queryParams);
    unset($queryParams['path']); // Remove path parameter from og:url
    unset($queryParams['spa']);  // Remove spa parameter from og:url
    if (!empty($queryParams)) {
        $ogUrl .= '?' . http_build_query($queryParams);
    }
}

// Check for playlistTitle and title query parameters for custom sharing descriptions
$playlistTitle = isset($_GET['playlistTitle']) ? strip_tags(urldecode($_GET['playlistTitle'])) : null;
$itemTitle = isset($_GET['title']) ? strip_tags(urldecode($_GET['title'])) : null;

// Build custom title prefix for sharing
if ($itemTitle && $playlistTitle) {
    $prefix = $itemTitle . ' от "' . $playlistTitle . '"';
} elseif ($itemTitle) {
    $prefix = $itemTitle;
} elseif ($playlistTitle) {
    $prefix = $playlistTitle;
} else {
    $prefix = null;
}

if ($prefix !== null) {
    $title = $prefix . ($title && trim($title) !== '' ? ' - ' . $title : '');
}

// Add site name to the end of the title for all pages except homepage, unless already present
if ($path !== '/' && mb_stripos($title, $siteName) === false) {
    $title .= ' | ' . $siteName;
}
?>

<!DOCTYPE html>
<html lang="bg">

<head>
    <meta charset="UTF-8" />
    <link rel="icon" href="/img/favicon-ming.png" />
    <link rel="icon" href="/img/favicon-ming_32x32.png" sizes="32x32" />
    <link rel="icon" href="/img/favicon-ming_48x48.png" sizes="48x48" />
    <link rel="icon" href="/img/favicon-ming_96x96.png" sizes="96x96" />
    <link rel="icon" href="/img/favicon-ming_144x144.png" sizes="144x144" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= htmlspecialchars($title) ?></title>

    <!-- Open Graph meta tags for social media sharing -->
    <meta property="og:type" content="website" />
    <meta property="og:locale" content="bg_BG">
    <meta property="og:site_name" content="<?= htmlspecialchars($siteName) ?>" />
    <meta name="description" content="<?= htmlspecialchars($description) ?>" />
    <?php if ($keywords): ?>
        <meta name="keywords" content="<?= htmlspecialchars($keywords) ?>" />
    <?php endif; ?>
    <meta property="og:title" content="<?= htmlspecialchars($title) ?>" />
    <meta property="og:description" content="<?= htmlspecialchars($description) ?>" />
    <meta property="og:image" content="<?= htmlspecialchars($imageUrl) ?>" />
    <meta property="og:image:secure_url" content="<?= htmlspecialchars($imageUrl) ?>" />
    <meta property="og:image:width" content="<?= htmlspecialchars($imageWidth) ?>" />
    <meta property="og:image:height" content="<?= htmlspecialchars($imageHeight) ?>" />
    <meta property="og:url" content="<?= htmlspecialchars($ogUrl) ?>" />

    <!-- Twitter Card meta tags -->
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:title" content="<?= htmlspecialchars($title) ?>" />
    <meta name="twitter:description" content="<?= htmlspecialchars($description) ?>" />
    <meta name="twitter:image" content="<?= htmlspecialchars($imageUrl) ?>" />

    <!-- Canonical URL -->
    <link rel="canonical" href="<?= htmlspecialchars($canonicalUrl) ?>" />

    <!-- JSON-LD structured data -->
    <script type="application/ld+json">
        {
            "@context": "https://schema.org",
            "@type": "WebPage",
            "name": <?= json_encode($title, JSON_UNESCAPED_UNICODE) ?>,
            "description": <?= json_encode($description, JSON_UNESCAPED_UNICODE) ?>,
            "url": <?= json_encode($canonicalUrl, JSON_UNESCAPED_UNICODE) ?>,
            "image": <?= json_encode($imageUrl, JSON_UNESCAPED_UNICODE) ?>,
            "inLanguage": "bg",
            "publisher": {
                "@type": "Organization",
                "name": "Адвентната българска мреж@",
                "url": "https://sdabg.net"
            }
        }
    </script>
</head>

<body>
    <?php
    if ($debug) {
        $debugVars = [
            'Title' => $title,
            'Description' => $description,
            'Image URL' => $imageUrl,
            'Image Width' => $imageWidth,
            'Image Height' => $imageHeight,
            'OG URL' => $ogUrl,
        ];
        echo "<div>";
        foreach ($debugVars as $label => $value) {
            echo "<b>{$label}:</b> " . htmlspecialchars($value) . "<br>";
        }
        echo "</div>";
        exit;
    }
    ?>
    <!-- Visible content for search engine indexing -->
    <h1><?= htmlspecialchars($title) ?></h1>
    <p><?= htmlspecialchars($description) ?></p>
</body>

</html>