<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Positive-only functional acceptance against the disposable local fixture.
if (
    getenv('H_SCRIPT_SEO_TEST') !== '1'
    || getenv('DB_NAME') !== 'fixture'
    || $argc !== 5
    || !preg_match('~^http://127\.0\.0\.1(?:/[^?]*)?$|^https://seo-fixture\.invalid(?:/[^?]*)?$~D', $argv[1])
    || !preg_match('~^[a-z0-9.-]+(?::[0-9]{1,5})?$~iD', $argv[2])
    || !in_array($argv[3], ['en,ru', 'ru,en'], true)
    || !in_array($argv[4], ['0', '17'], true)
) {
    fwrite(STDERR, "Usage: php tests/seo_positive_http.php BASE_URL HOST_HEADER en,ru|ru,en 0|17\n");
    exit(2);
}
require __DIR__ . '/helpers/seo_http.php';
require __DIR__ . '/helpers/seo_document.php';
require dirname(__DIR__) . '/module/_config.php';
$locales = explode(',', $argv[3]);
$primary = $locales[0];
$expectedCount = (int)$argv[4];
$htmlDirectory = getenv('SEO_HTML_DIR') ?: '';
if ($htmlDirectory !== '' && !is_dir($htmlDirectory)) {
    $check(mkdir($htmlDirectory, 0700, true), 'Create HTML validation output directory');
}
$saveHtml = static function (string $url, string $html) use ($htmlDirectory, $check): void {
    if ($htmlDirectory !== '') {
        $check(file_put_contents($htmlDirectory . '/' . hash('sha256', $url) . '.html', $html) !== false, 'Save rendered HTML');
    }
};
$rootPath = rtrim((string)parse_url($base, PHP_URL_PATH), '/') . '/';
$httpsRoot = 'https://' . $host . $rootPath;
$relative = static function (string $url) use ($rootPath, $host, $check): string {
    $urlHost = parse_url($url, PHP_URL_HOST);
    $check($urlHost === null || $urlHost === $host, 'No cross-origin target: ' . $url);
    $path = (string)parse_url($url, PHP_URL_PATH);
    $check(str_starts_with($path, $rootPath), 'Target stays inside installation: ' . $url);
    $query = parse_url($url, PHP_URL_QUERY);
    return '/' . substr($path, strlen($rootPath)) . ($query === null ? '' : '?' . $query);
};
$expectedAlternates = static function (array $pathsByLocale, ?array $available = null) use ($locales, $primary, $httpsRoot): array {
    $alternates = [];
    foreach ($available ?? $locales as $locale) {
        $alternates[$locale] = $httpsRoot . $locale . '/' . $pathsByLocale[$locale];
    }
    if (isset($alternates[$primary])) {
        $alternates['x-default'] = $alternates[$primary];
    }
    return $alternates;
};
// Derive expected article inventory, slugs, and visible copy from the deterministic fixture seed.
$expectedArticles = [];
$expectedSitemap = [];
$articleExpectationsByUrl = [];
for ($i = 0; $i < $expectedCount; $i++) {
    $id = 7001 + $i * 13;
    $paths = [
        'en' => 'show/' . $id . '/article-' . $i . '/',
        'ru' => 'show/' . $id . '/novost-' . $i . '/',
    ];
    $topics = [
        'en' => 'Article ' . $i,
        'ru' => 'Новость ' . $i,
    ];
    $texts = [
        'en' => 'English article ' . $i,
        'ru' => 'Русская новость ' . $i,
    ];
    $expectedArticles[$id] = ['paths' => $paths, 'topics' => $topics, 'texts' => $texts];
    $alternates = $expectedAlternates($paths);
    foreach ($locales as $locale) {
        $articleUrl = $httpsRoot . $locale . '/' . $paths[$locale];
        $expectedSitemap[$articleUrl] = $alternates;
        $articleExpectationsByUrl[$articleUrl] = [
            'locale' => $locale,
            'id' => $id,
            'topic' => $topics[$locale],
            'text' => $texts[$locale],
            'other_text' => $texts[$locale === 'en' ? 'ru' : 'en'],
        ];
    }
}
$publicPaths = [];
$sitemapStaticPaths = [];
foreach ($_rwlinks as $module => $route) {
    if (($route['indexable'] ?? false) && isset($route['sitemap'])) {
        $routePath = $module === 'index' ? '' : $route[0] . '/';
        $publicPaths[] = $routePath;
        if ($module !== 'udp/intro') {
            $sitemapStaticPaths[] = $routePath;
        }
        if (in_array($module, ['news', 'faq', 'review'], true)) {
            $publicPaths[] = $route[0] . '/?page=2';
        }
    }
}
sort($sitemapStaticPaths);
$check($sitemapStaticPaths === ['', 'contacts/', 'faq/', 'news/', 'reviews/', 'rules/'], 'Expected static sitemap routes with intro disabled');
foreach ($sitemapStaticPaths as $routePath) {
    $samePaths = array_fill_keys($locales, $routePath);
    // Installer seeds unmarked legacy FAQ entries; only configured primary is indexable.
    $available = $routePath === 'faq/' ? [$primary] : $locales;
    $alternates = $expectedAlternates($samePaths, $available);
    foreach ($available as $locale) {
        $expectedSitemap[$httpsRoot . $locale . '/' . $routePath] = $alternates;
    }
}
$retiredPaths = ['/about', '/about/', '/en/about', '/en/about/', '/ru/about', '/ru/about/'];
foreach ($retiredPaths as $path) {
    $run([$path => [$path]]);
    $response = $results[$path];
    $check($response['status'] === 404 && !preg_match('/^Location:/mi', $response['headers']), 'Direct 404 without Location: ' . $path);
}
$checkPublicLink = static function (string $url) use ($rootPath, $retiredPaths, $check): void {
    $path = (string)parse_url($url, PHP_URL_PATH);
    if (str_starts_with($path, $rootPath)) {
        $path = substr($path, strlen($rootPath));
    }
    $check(!in_array('/' . ltrim($path, '/'), $retiredPaths, true), 'Retired About link: ' . $url);
};
$run(['root' => ['/'], 'sitemap' => ['/sitemap.xml'], 'robots' => ['/robots.txt']]);
$check($results['root']['status'] === 301 && $relative($results['root']['location']) === '/' . $primary . '/', 'Legacy root redirects once to fixture primary locale');
$baselineSitemap = $results['sitemap'];
$baselineRobots = $results['robots']['body'];
preg_match_all('/^Sitemap: (.+)$/m', $baselineRobots, $sitemapLinks);
$check(array_map('trim', $sitemapLinks[1]) === [$httpsRoot . 'sitemap.xml'], 'Exactly one installation sitemap in robots');
$document = new DOMDocument();
$check($document->loadXML($baselineSitemap['body'], LIBXML_NONET), 'Well-formed sitemap');
$xpath = new DOMXPath($document);
$xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
$xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');
$entries = [];
$sitemapItemIdsByLocale = array_fill_keys($locales, []);
foreach ($xpath->query('/s:urlset/s:url') as $node) {
    $url = $xpath->evaluate('string(s:loc)', $node);
    $checkPublicLink($url);
    $check(str_starts_with($url, $httpsRoot) && !isset($entries[$url]), 'Unique HTTPS installation URL');
    $alternates = [];
    foreach ($xpath->query('x:link', $node) as $link) {
        $lang = $link->getAttribute('hreflang');
        $check(!isset($alternates[$lang]) && $link->getAttribute('rel') === 'alternate', 'Unique sitemap alternate');
        $alternates[$lang] = $link->getAttribute('href');
        $checkPublicLink($alternates[$lang]);
    }
    $entries[$url] = $alternates;
    if (preg_match('~^/([^/]+)/show/([0-9]+)/~', $relative($url), $item)) {
        $sitemapItemIdsByLocale[$item[1]][] = (int)$item[2];
    }
}
$actualSitemapUrls = array_keys($entries);
$expectedSitemapUrls = array_keys($expectedSitemap);
sort($actualSitemapUrls);
sort($expectedSitemapUrls);
$check($actualSitemapUrls === $expectedSitemapUrls, 'Sitemap contains exact expected bilingual URL inventory; missing=' . implode(',', array_diff($expectedSitemapUrls, $actualSitemapUrls)) . '; unexpected=' . implode(',', array_diff($actualSitemapUrls, $expectedSitemapUrls)));
foreach ($expectedSitemap as $url => $expectedAlts) {
    $check($entries[$url] === $expectedAlts, 'Exact sitemap hreflang cluster: ' . $url);
}
$expectedItemIds = array_keys($expectedArticles);
sort($expectedItemIds);
foreach ($locales as $locale) {
    $actualIds = $sitemapItemIdsByLocale[$locale];
    sort($actualIds);
    $check($actualIds === $expectedItemIds, 'Exact sitemap article ID inventory for ' . $locale);
}
$requestCount = count($results);
$results = [];
$fingerprint = static function (string $html) use ($parse, $check, $checkPublicLink): array {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('//link[@hreflang]/@href | //nav//a/@href | //footer//a/@href') as $href) {
        $checkPublicLink($href->value);
    }
    $main = $xpath->query('//main');
    $check($main->length === 1, 'Exactly one main content element');
    // Forms contain per-session CSRF tokens. Compare visible content and metadata, not secrets.
    foreach ($xpath->query('//main//script | //main//style') as $node) {
        $node->parentNode->removeChild($node);
    }
    return [$parse($html), preg_replace('/\s+/u', ' ', trim($main->item(0)->textContent))];
};
$extractNewsIds = static function (string $html, string $locale, int $page) use ($relative, $check, $expectedArticles): array {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $ids = [];
    $hasFirstPageLink = false;
    foreach ($xpath->query('//main//a[@href]') as $node) {
        $href = trim($node->getAttribute('href'));
        if ($href === '' || str_starts_with($href, '#') || preg_match('~^(?:javascript|mailto|tel):~i', $href)) {
            continue;
        }
        $rel = (str_starts_with($href, '/') || preg_match('~^https?://~i', $href)) ? $relative($href) : '/' . ltrim($href, '/');
        if ($rel === '/' . $locale . '/news/') {
            $hasFirstPageLink = true;
        }
        $check(!preg_match('~[?&]page=1(?:&|#|$)~', $rel), 'Redundant first-page link: ' . $rel);
        if (preg_match('~^/' . preg_quote($locale, '~') . '/show/([0-9]+)(?:/|$)~', $rel, $match)) {
            $id = (int)$match[1];
            $check(isset($expectedArticles[$id]), 'Unexpected article ID in listing: ' . $rel);
            $check($rel === '/' . $locale . '/' . $expectedArticles[$id]['paths'][$locale], 'Article listing link uses exact localized path: ' . $rel);
            $ids[$id] = true;
        }
    }
    if ($page === 2 && $expectedArticles) {
        $check($hasFirstPageLink, 'Second news page links back to the base listing: ' . $locale);
    }
    $list = array_keys($ids);
    sort($list);
    return $list;
};
// Crawl every expected sitemap target without cookies and verify metadata plus visible article text.
foreach ($entries as $url => $alternates) {
    $run(['target' => [$relative($url)]]);
    $response = $results['target'];
    [$seo, $visibleText] = $fingerprint($response['body']);
    $saveHtml($url, $response['body']);
    $check($response['status'] === 200 && $response['location'] === '', 'Direct sitemap target: ' . $url);
    $check($seo['canonical_count'] === 1 && $seo['canonical'] === $url && $seo['alternates'] === $alternates, 'Sitemap/HTML agreement: ' . $url);
    $check(!str_contains($seo['robots'], 'noindex') && !preg_match('/^X-Robots-Tag:.*noindex/mi', $response['headers']), 'Indexable sitemap target');
    foreach ($alternates as $alternate) {
        $check(isset($entries[$alternate]) && $entries[$alternate] === $alternates, 'Reciprocal sitemap cluster');
    }
    if (isset($articleExpectationsByUrl[$url])) {
        $expectedArticle = $articleExpectationsByUrl[$url];
        $check($seo['language'] === $expectedArticle['locale'], 'Article HTML language: ' . $url);
        $articleDocument = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $articleDocument->loadHTML('<?xml encoding="utf-8"?>' . $response['body']);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $articleXpath = new DOMXPath($articleDocument);
        $check($articleXpath->query('//main/article/header/h1')->length === 1 && $articleXpath->evaluate('normalize-space(//main/article/header/h1)') === $expectedArticle['topic'], 'Exact article visible topic: ' . $url);
        $paragraphs = [];
        foreach ($articleXpath->query('//main/article//p') as $paragraph) {
            $paragraphs[] = trim($paragraph->textContent);
        }
        $check($paragraphs === [$expectedArticle['text']], 'Exact article visible body: ' . $url);
        $check(!str_contains($visibleText, $expectedArticle['other_text']), 'Article does not leak other locale text: ' . $url);
    }
    $requestCount++;
    $results = [];
}
// Verify exact news listing inventory on all 6 pages for count=17, or empty listings for count=0.
$descArticleIds = array_reverse($expectedItemIds);
$expectedListingPages = $expectedCount === 0 ? [1 => [], 2 => []] : [];
if ($expectedCount === 17) {
    foreach (array_chunk($descArticleIds, 3) as $index => $chunk) {
        sort($chunk);
        $expectedListingPages[$index + 1] = $chunk;
    }
    $check(count($expectedListingPages) === 6, 'Seeded news spans exactly 6 listing pages');
}
foreach ($locales as $locale) {
    $seenListingIds = [];
    foreach ($expectedListingPages as $page => $expectedPageIds) {
        $path = $page === 1 ? 'news/' : 'news/?page=' . $page;
        $url = '/' . $locale . '/' . $path;
        $run(['listing' => [$url]]);
        $response = $results['listing'];
        $check($response['status'] === 200 && $response['location'] === '', 'News listing response: ' . $url);
        $seo = $parse($response['body']);
        $check($seo['language'] === $locale, 'News listing language: ' . $url);
        $check($seo['canonical_count'] === 1 && $seo['canonical'] === $httpsRoot . $locale . '/' . $path, 'Exact news listing canonical: ' . $url);
        $check($seo['alternates'] === $expectedAlternates(array_fill_keys($locales, $path)), 'Exact news listing hreflang: ' . $url);
        $foundIds = $extractNewsIds($response['body'], $locale, $page);
        $check(count($foundIds) === count($expectedPageIds) && $foundIds === $expectedPageIds, 'Exact news listing IDs on ' . $url);
        foreach ($foundIds as $id) {
            $seenListingIds[$id] = true;
        }
        $requestCount++;
        $results = [];
    }
    $allSeenIds = array_keys($seenListingIds);
    sort($allSeenIds);
    $check($allSeenIds === $expectedItemIds, 'Complete news listing ID inventory for ' . $locale);
}
// Matrix one known seeded article when present; slugs are derived from fixture titles.
$articleId = $expectedCount === 0 ? null : 7001;
$matrixCount = 0;
foreach ($locales as $locale) {
    $localePaths = $publicPaths;
    $localeExpectedAlternates = [];
    foreach ($publicPaths as $path) {
        $faq = str_starts_with($path, 'faq/');
        $localeExpectedAlternates[$path] = $faq && $locale !== $primary ? [] : $expectedAlternates(array_fill_keys($locales, $path), $faq ? [$primary] : $locales);
    }
    if ($articleId !== null) {
        $expectedArticlePath = '/' . $locale . '/' . $expectedArticles[$articleId]['paths'][$locale];
        $probePath = '/' . $locale . '/show/' . $articleId . '/';
        $run(['article' => [$probePath]]);
        $probe = $results['article'];
        $check($probe['status'] === 301 && $relative($probe['location']) === $expectedArticlePath, 'Article ID redirects to exact localized slug: ' . $probePath);
        $articleRel = $expectedArticles[$articleId]['paths'][$locale];
        $localePaths[] = $articleRel;
        $localeExpectedAlternates[$articleRel] = $expectedAlternates($expectedArticles[$articleId]['paths']);
        $requestCount++;
        $results = [];
    }
    foreach ($localePaths as $path) {
        $url = '/' . $locale . '/' . $path;
        $cases = ['baseline' => [$url]];
        if (in_array($path, ['news/', 'faq/', 'reviews/'], true)) {
            // Compare rendered content, canonical, all alternates and language links with the base URL.
            $cases['first-page'] = [$url . '?page=1'];
        }
        foreach (array_merge([''], $locales) as $cookie) {
            foreach (array_merge(['', 'zz;q=1,*;q=0.1'], $locales) as $accept) {
                $cases['matrix:' . $cookie . ':' . $accept] = [$url, $cookie === '' ? '' : 'lang=' . $cookie, $accept];
            }
        }
        $run($cases);
        $baseline = $results['baseline'];
        if ($path === 'intro/' && $baseline['status'] === 302) {
            $check($relative($baseline['location']) === '/' . $locale . '/', 'Disabled intro preserves locale');
        } else {
            $check($baseline['status'] === 200, 'Public response: ' . $url);
        }
        $expected = $baseline['status'] === 200 ? $fingerprint($baseline['body']) : null;
        if ($expected !== null) {
            $saveHtml($httpsRoot . ltrim($url, '/'), $baseline['body']);
        }
        foreach ($results as $key => $result) {
            $check($result['status'] === $baseline['status'] && $result['location'] === $baseline['location'], 'Preference-independent status: ' . $url . ' ' . $key);
            if ($expected !== null) {
                $actual = $fingerprint($result['body']);
                $check($actual === $expected, 'URL determines main text and metadata: ' . $url . ' ' . $key);
                $check($actual[0]['language'] === $locale, 'URL language');
                $check($actual[0]['canonical_count'] === 1 && $actual[0]['canonical'] === $httpsRoot . $locale . '/' . $path, 'Exact same-locale HTTPS canonical: ' . $url);
                $check($actual[0]['alternates'] === $localeExpectedAlternates[$path], 'Exact expected hreflang and x-default: ' . $url);
                $check(str_contains($actual[0]['robots'], 'noindex') === (str_starts_with($path, 'faq/') && $locale !== $primary), 'Expected indexability: ' . $url);
                $check(!preg_match('/^Vary:.*\bCookie\b/mi', $result['headers']), 'Public locale content does not require Vary: Cookie');
                // Existing pages contain session/user chrome: shared caches must obey no-store.
                $check((bool)preg_match('/^Cache-Control:.*\bno-store\b/mi', $result['headers']), 'Personalized response protected from shared caching');
            }
        }
        $matrixCount += count($results);
        $requestCount += count($results);
        $results = [];
    }
    $run([
        'legacy' => ['/news?page=2&utm_source=seo', 'lang=' . $locale, $locale],
        'private' => ['/login', 'lang=' . $locale],
        'sitemap' => ['/sitemap.xml', 'lang=' . $locale, $locale],
        'robots' => ['/robots.txt', 'lang=' . $locale, $locale],
    ]);
    $check($results['legacy']['status'] === 301 && $relative($results['legacy']['location']) === '/' . $primary . '/news/?page=2&utm_source=seo', 'Deterministic ordinary redirect');
    $private = $parse($results['private']['body']);
    $check($private['language'] === $locale && $private['canonical_count'] === 0 && $private['alternates'] === [], 'Private cookie workflow preserved');
    $check($results['sitemap']['body'] === $baselineSitemap['body'] && !preg_match('/^Set-Cookie:/mi', $results['sitemap']['headers']), 'Stateless sitemap');
    $check($results['robots']['body'] === $baselineRobots, 'Stateless robots');
    $requestCount += count($results);
    $results = [];
}

$run(['normal-missing' => ['/' . $primary . '/show/?id=2147483647'], 'normal-slash' => ['/' . $primary . '/news?page=2']]);
$check($results['normal-missing']['status'] === 404, 'Missing article returns 404');
$check($results['normal-slash']['status'] === 301 && $relative($results['normal-slash']['location']) === '/' . $primary . '/news/?page=2', 'Ordinary slash redirect preserves pagination');
$requestCount += count($results);
echo 'SEO positive HTTP passed (' . implode(',', $locales) . '; count=' . $expectedCount . '; ' . count($entries) . ' sitemap URLs; ' . $matrixCount . ' matrix responses; ' . $requestCount . " total requests).\n";
