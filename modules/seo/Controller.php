<?php

declare(strict_types=1);

namespace Modules\Seo;

use Core\Modules;
use Core\Response;
use Core\Seo;

final class Controller
{
    /**
     * Paths with nothing for a search engine: form and API endpoints, and the
     * admin portal. Private *pages* (accounts, tier list, quiz forms) are kept
     * out with a noindex tag instead, because a crawler blocked here would never
     * see that tag, and a blocked URL can still be listed if something links to it.
     */
    private const DISALLOW = ['/admin', '/visit', '/consent', '/theme', '/contact', '/logout'];

    public function robots(): Response
    {
        $lines = ['User-agent: *'];
        foreach (self::DISALLOW as $path) {
            $lines[] = 'Disallow: ' . $path;
        }

        $origin = Seo::origin();
        if ($origin !== '') {
            $lines[] = '';
            $lines[] = 'Sitemap: ' . $origin . '/sitemap.xml';
        }

        return new Response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function sitemap(): Response
    {
        $origin = Seo::origin();
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $urls = '';
        foreach (Modules::sitemapEntries() as $entry) {
            $urls .= '  <url><loc>' . $esc($origin . $entry['loc']) . '</loc>'
                . (isset($entry['lastmod']) ? '<lastmod>' . $esc($entry['lastmod']) . '</lastmod>' : '')
                . "</url>\n";
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
            . $urls . '</urlset>' . "\n";

        return new Response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
