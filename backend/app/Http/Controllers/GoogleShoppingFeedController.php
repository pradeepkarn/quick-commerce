<?php

namespace App\Http\Controllers;

use App\SEO\Feeds\GoogleShoppingFeed;
use Illuminate\Http\Response;

class GoogleShoppingFeedController extends Controller
{
    /**
     * The product feed for Google Merchant Center: /feeds/google-shopping.xml
     */
    public function __invoke(GoogleShoppingFeed $feed): Response
    {
        return response($feed->xml(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            // A data file for Merchant Center, not a page for search results
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
