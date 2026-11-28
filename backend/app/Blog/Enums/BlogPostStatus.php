<?php

namespace App\Blog\Enums;

/**
 * A post is a draft or published. A published post with a future date shows as scheduled and goes live on its own.
 */
enum BlogPostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
