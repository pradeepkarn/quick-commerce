<?php

namespace App\Http\Controllers;

use App\Support\SeoData;
use Illuminate\Http\Response;

class RobotsController extends Controller
{
    public function __invoke(): Response
    {
        // SEO_INDEXING decides; when it is not set, only production may be crawled. Only the landing and legal
        // pages are public: customers shop in the app
        if (SeoData::indexingAllowed()) {
            $lines = [
                'User-agent: *',
                'Disallow: /admin/',
                'Disallow: /seller/',
            ];
        } else {
            $lines = [
                'User-agent: *',
                'Disallow: /',
            ];
        }

        $content = implode("\n", $lines)."\n";

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
