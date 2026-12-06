<?php

namespace App\Support;

/**
 * The logo's colours for emails (docs/brand-theme.md). Emails need plain hex values written into the HTML, since
 * mail apps ignore the site's CSS.
 */
final class EmailTheme
{
    /** Brand purple: headings, buttons, links (name kept for existing callers) */
    public const GREEN = '#6C2BD9';

    /** Sunshine yellow: highlights */
    public const YELLOW = '#FEBA04';

    /** Coral: warnings */
    public const CORAL = '#FE6448';

    /** Leaf green: good news (savings, success) */
    public const LEAF = '#8AD459';

    public const SKY = '#3FB5EB';

    /** Page background */
    public const CREAM = '#FFF8EC';

    /** Soft panels inside the card */
    public const PANEL = '#FFFBF3';

    public const TEXT = '#1F3A30';

    public const MUTED = '#6B7F76';

    /** Darker coral and leaf for text on white (readable) */
    public const CORAL_TEXT = '#C2412A';

    public const LEAF_TEXT = '#2F7D1F';

    public const FONT = "Inter, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";

    public const HEADING_FONT = "Nunito, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
}
