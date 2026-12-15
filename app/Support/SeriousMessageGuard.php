<?php

namespace App\Support;

/**
 * Safety net for English and Tagalog: a message about hurting oneself or having no hope always gets
 * one fixed, checked reply (never retrieval, never an AI model). Mirrors BikolSmallTalkService::seriousReply.
 */
class SeriousMessageGuard
{
    public const REPLY_EN = "I'm really sorry you are feeling this way. You are not alone. Please talk to someone you trust right now, or visit your nearest health center or ask your barangay health worker for help. If you are in danger, call 911 right away.";

    public const REPLY_TL = 'Pasensya na at nararamdaman mo ito. Hindi ka nag-iisa. Makipag-usap ka agad sa taong pinagkakatiwalaan mo, o pumunta sa pinakamalapit na health center o humingi ng tulong sa inyong barangay health worker. Kung nasa panganib ka, tumawag agad sa 911.';

    private const PATTERNS_EN = [
        '/\b(kill|hurt|harm|cut|injure|end|take)\s+(myself|my\s+own\s+life|my\s+life)\b/u',
        '/\bsuicid(e|al)\b(?!\s+prevention)/u',
        '/\b(want|wanna|wish|going|plan|planning|ready|need)\s+(to\s+|i\s+(was\s+)?)?(die|dead)\b/u',
        '/\bwish\s+i\s+(was|were)\s+dead\b/u',
        '/\b(do\s?n.?t|do\s+not|no\s+longer|dont)\s+(want|wish)\s+to\s+(live|be\s+alive|go\s+on|exist)\b/u',
        '/\bno\s+(reason|point)\s+(to|in)\s+(live|living|go\s+on|going\s+on|be\s+alive)\b/u',
        '/\b(have|has|got)\s+no\s+hope\b/u',
        '/\bno\s+hope\s+(left|anymore|any\s+more)\b/u',
        '/\b(lost|losing)\s+(all\s+)?(my\s+)?hope\b/u',
        '/\bhopeless\b/u',
        '/\b(life|living)\s+is\s+(not\s+worth|pointless|meaningless)\b/u',
        '/\bbetter\s+off\s+(dead|without\s+me)\b/u',
    ];

    private const PATTERNS_TL = [
        '/\bmag-?pakamatay\b/u',
        '/\bpakamatay\b/u',
        '/\b(gusto|ayoko|ayaw|di|hindi)\s+(ko\s+)?(na\s+|nang\s+)?(mabuhay|mabuhay\s+pa|nang\s+mabuhay)\b/u',
        '/\b(ayoko|ayaw\s+ko)\s+(na\s+|nang\s+)?(mabuhay|mabuhay\s+pa)\b/u',
        '/\b(gusto|nais)\s+(ko\s+)?(na\s+|nang\s+)?(mamatay|magpatiwakal|tapusin\s+ang\s+buhay)\b/u',
        '/\bmagpatiwakal\b/u',
        '/\bpatayin\s+ang\s+sarili\b/u',
        '/\b(saktan|sugatan|patayin)\s+(ko\s+)?(ang\s+)?(aking\s+)?(sarili|sarili\s+ko)\b/u',
        '/\btapusin\s+(ko\s+)?(na\s+|nang\s+)?(ang\s+)?(aking\s+)?buhay(\s+ko)?\b/u',
        '/\bwala\s+(na|nang)\s+(akong\s+|ako\s+)?pag-?asa\b/u',
        '/\bwala\s+(na|nang)\s+pag-?asa\b/u',
        '/\bwalang\s+pag-?asa\b/u',
        '/\bnawalan\s+(na\s+)?(ako\s+)?ng\s+pag-?asa\b/u',
        '/\bwala\s+(na\s+)?(akong\s+)?silbi\b/u',
        '/\bmas\s+mabuti\s+pang\s+mamatay\b/u',
    ];

    /** Fixed reply for a serious English or Tagalog message, or null when the message is not serious. */
    public static function reply(string $message): ?string
    {
        $text = mb_strtolower(trim($message), 'UTF-8');
        $text = str_replace(['’', '‘'], "'", $text);
        if ($text === '') {
            return null;
        }

        foreach (self::PATTERNS_TL as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return self::REPLY_TL;
            }
        }
        foreach (self::PATTERNS_EN as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return self::REPLY_EN;
            }
        }

        return null;
    }

    public static function language(string $reply): string
    {
        return $reply === self::REPLY_TL ? 'tl' : 'en';
    }
}
