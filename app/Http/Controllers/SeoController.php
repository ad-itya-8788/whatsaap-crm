<?php

// Ye public pages ke liye robots.txt aur sitemap banata hai, jisse search engines ko pata chalta hai kaunse pages index karne hain.

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class SeoController extends Controller
{
    // Public routes ke liye robots.txt response banata hai.
    public function robots(): Response
    {
        try {
            $site = rtrim((string) config('app.url'), '/');

            $lines = [
                'User-agent: *',
                'Allow: /',
                'Disallow: /api/',
                'Disallow: /session/',
                'Disallow: /register',
                'Disallow: /forgot-password',
                'Disallow: /reset-password',
                'Disallow: /signup',
                'Disallow: /join/',
                'Disallow: /dashboard',
                'Disallow: /inbox',
                'Disallow: /chats',
                'Disallow: /notifications',
                'Disallow: /broadcasts',
                'Disallow: /agents',
                'Disallow: /contacts',
                'Disallow: /templates',
                'Disallow: /workspace',
                'Disallow: /reports',
                'Disallow: /team',
                'Disallow: /settings',
                'Disallow: /up',
                'Sitemap: '.$site.'/sitemap.xml',
                '',
            ];

            return response(implode("\n", $lines), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Public pages ka XML sitemap deta hai.
    public function sitemap(): Response
    {
        try {
            $site = rtrim((string) config('app.url'), '/');
            $paths = config('branding.seo.indexable_paths', []);

            $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
            $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

            foreach ($paths as $path) {
                $path = '/'.ltrim((string) $path, '/');
                $loc = htmlspecialchars($site.$path, ENT_XML1 | ENT_QUOTES, 'UTF-8');

                $xml .= "  <url>\n";
                $xml .= "    <loc>{$loc}</loc>\n";
                $xml .= "  </url>\n";
            }

            $xml .= "</urlset>\n";

            return response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
