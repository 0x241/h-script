<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
use HScript\Http\LocaleRouter;
use HScript\Http\PublicSeo;
require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/module/_config.php';

$checks = 0;
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) throw new RuntimeException($name);
    $checks++;
};
$router = new LocaleRouter($_rwlinks);
$router->setLocales(['ru', 'en']);
$both = '{!ru!}Русский текст{!en!}English text{!!}';
$check($router->url('review', 'reviews', 'en', ['sort' => 'nTS0', 'page' => '3', 'utm_source' => 'email'], 'ref', true) === 'en/reviews/?page=3&sort=nTS0', 'Review canonical keeps page and sort only');
$check($router->url('news/show', 'show/42/', 'en') === 'en/show/42/' && $router->parse('en/show/42/')['id'] === '42', 'Empty-slug article URL round trip');
$check(PublicSeo::textAvailable('{!ru!}<img src="a.png">{!en!}<img src="b.png">{!!}', 'en', 'ru'), 'Media-only translation is non-empty');
$faqRows = [['fQuestion' => $both, 'fAnswer' => $both, 'fCat' => '']];
$check(PublicSeo::contentLocales($faqRows, PublicSeo::contentFields('faq', 'list'), ['ru', 'en'], 'ru') === ['ru', 'en'], 'FAQ optional category allows translated list');
$reviewRows = [['oText' => $both], ['oText' => 'Source only']];
$check(PublicSeo::contentLocales($reviewRows, PublicSeo::contentFields('review', 'list'), ['ru', 'en'], 'ru') === ['ru'], 'Reviews require every row to be translated');
$symbolPaths = PublicSeo::newsPaths('show', ['nID' => 42, 'nTopic' => '{!ru!}***{!en!}!!!{!!}'], ['ru', 'en'], 'ru');
$check($symbolPaths === ['ru' => 'show/42/', 'en' => 'show/42/'] && PublicSeo::metadata($router, 'https://example.test/', 'news/show', $symbolPaths['en'], 'en', ['ru', 'en'], [], '', true, $symbolPaths)['canonical'] === 'https://example.test/en/show/42/', 'Symbol-only title falls back to ID canonical');
echo "SEO positive component checks passed ($checks checks).\n";
