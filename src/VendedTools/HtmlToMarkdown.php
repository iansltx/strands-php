<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use DOMComment;
use DOMDocument;
use DOMDocumentType;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * HTML to markdown extraction for the web fetch tool.
 *
 * Converts fetched HTML into markdown suitable for a model to read. Non-content
 * elements are removed and data: URI images are replaced with their alt text
 * so large inline blobs do not bloat the output. The page title is prepended.
 *
 * This is a libxml/DOMDocument port of the upstream BeautifulSoup + markdownify
 * pipeline (MarkdownConverter with heading_style="ATX" and bullets="-").
 */
final class HtmlToMarkdown
{
    private const DROPPED_ELEMENTS = [
        'script',
        'style',
        'noscript',
        'template',
        'svg',
        'canvas',
        'iframe',
        'object',
        'embed',
        'video',
        'audio',
        'form',
        'input',
        'button',
        'select',
        'textarea',
        'nav',
    ];

    /** Block-level elements whose boundary whitespace is trimmed. */
    private const BLOCK_WHITESPACE_TAGS = [
        'p',
        'blockquote',
        'article',
        'div',
        'section',
        'ol',
        'ul',
        'li',
        'dl',
        'dt',
        'dd',
        'table',
        'thead',
        'tbody',
        'tfoot',
        'tr',
        'td',
        'th',
    ];

    private const HEADING_PATTERN = '/^h(\d+)/';
    private const SCRIPT_SCHEMES = ['javascript', 'vbscript'];
    private const BLOCK_MARKER = '/^([^\S\n]*)(?=[-=>]|~~~|~{1,2}\s*$|(?:\+|#{1,6}|[0-9]+[.)])(?: |[^\S\n]*$))([0-9]*)/mu';

    public static function convert(string $html): string
    {
        $document = new DOMDocument();
        $previousInternalErrors = libxml_use_internal_errors(true);
        try {
            // libxml assumes ISO-8859-1 without a prolog; the caller hand us UTF-8 text.
            $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousInternalErrors);
        }
        if (!$loaded) {
            return self::degraded($html);
        }
        $root = $document->documentElement;
        if (!$root instanceof DOMElement) {
            return self::degraded($html);
        }

        self::sanitizeTree($root);
        $title = self::takeTitle($document);
        self::removeHead($root);
        $markdown = self::trimUnicodeWhitespace(self::convertNode($root, []));
        if ($title !== '') {
            $markdown = rtrim('# ' . $title . "\n\n" . $markdown);
        }

        return $markdown;
    }

    /**
     * Fallback when the parser rejects the markup: degrade to stripped text.
     */
    private static function degraded(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\t ]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return self::trimUnicodeWhitespace(self::escapeBlockMarkers(self::escapeBodyText($text), false));
    }

    /** Remove the first nonempty title so it can lead the document. */
    private static function takeTitle(DOMDocument $document): string
    {
        while (($title = $document->getElementsByTagName('title')->item(0)) instanceof DOMElement) {
            $text = self::plainTitle($title->textContent);
            self::removeNode($title);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    private static function plainTitle(string $text): string
    {
        return trim(strtr(self::escapeAttributeText($text), ['*' => '\*', '_' => '\_']));
    }

    private static function removeHead(DOMElement $root): void
    {
        $head = $root->getElementsByTagName('head')->item(0);
        if ($head instanceof DOMElement && $head->parentNode !== null) {
            self::removeNode($head);
        }
    }

    /** Remove non-content elements and unsafe/oversized links and images in place. */
    private static function sanitizeTree(DOMElement $root): void
    {
        foreach (self::DROPPED_ELEMENTS as $tag) {
            $elements = $root->getElementsByTagName($tag);
            while (($element = $elements->item(0)) instanceof DOMElement) {
                if ($element->parentNode === null) {
                    break;
                }
                self::removeNode($element);
            }
        }

        // Script-scheme sources are discarded. The renderer keeps only the alt text of data images.
        foreach (self::descendants($root, ['img']) as $image) {
            if ($image->parentNode === null) {
                continue;
            }
            if (in_array(self::urlScheme($image->getAttribute('src')), self::SCRIPT_SCHEMES, true)) {
                self::removeNode($image);
            }
        }

        foreach (self::descendants($root, ['a']) as $anchor) {
            if ($anchor->parentNode === null) {
                continue;
            }
            $scheme = self::urlScheme($anchor->getAttribute('href'));
            if ($scheme === 'data' || in_array($scheme, self::SCRIPT_SCHEMES, true)) {
                self::unwrapElement($anchor);
            }
        }
    }

    /** @param list<string> $parentTags */
    private static function convertNode(DOMNode $node, array $parentTags, bool $inLine = false): string
    {
        if ($node instanceof DOMText) {
            return self::textOf($node, $parentTags, $inLine);
        }

        $tag = $node instanceof DOMElement ? strtolower($node->nodeName) : '';
        if ($tag === 'title' && $node instanceof DOMElement) {
            $title = self::plainTitle($node->textContent);

            return $title === '' ? '' : "\n\n# " . $title . "\n\n";
        }
        $shouldRemoveWhitespaceInside = self::removesWhitespaceInside($node);

        $children = [];
        foreach ($node->childNodes as $child) {
            if (self::ignoresNode($child, $shouldRemoveWhitespaceInside)) {
                continue;
            }
            $children[] = $child;
        }

        $parentTagsForChildren = $parentTags;
        if ($tag !== '') {
            $parentTagsForChildren[] = $tag;
            if (self::isHeadingTag($tag) || $tag === 'td' || $tag === 'th') {
                $parentTagsForChildren[] = '_inline';
            }
            if (in_array($tag, ['pre', 'code', 'kbd', 'samp'], true)) {
                $parentTagsForChildren[] = '_noformat';
            }
        }

        $childStrings = [];
        if (in_array($tag, [...self::BLOCK_WHITESPACE_TAGS, 'pre', 'caption', 'figcaption'], true) || self::isHeadingTag($tag)) {
            $inLine = in_array($tag, ['tr', 'td', 'th'], true);
        }
        foreach ($children as $child) {
            $converted = self::convertNode($child, $parentTagsForChildren, $inLine);
            if ($converted !== '') {
                $childStrings[] = $converted;
                $lastLineBreak = strrpos($converted, "\n");
                if ($lastLineBreak !== false) {
                    $inLine = self::trimUnicodeWhitespace(substr($converted, $lastLineBreak + 1)) !== '';
                } elseif (self::trimUnicodeWhitespace($converted) !== '') {
                    $inLine = true;
                }
            }
        }

        if ($tag === 'pre' || self::hasPreAncestor($node)) {
            $text = implode('', $childStrings);
        } else {
            $text = self::collapseBoundaryNewlines($childStrings);
        }

        return self::convertTag($node, $tag, $text, $parentTags);
    }

    /**
     * @param list<string> $parentTags
     */
    private static function convertTag(
        DOMNode $node,
        string $tag,
        string $text,
        array $parentTags,
    ): string {
        if (!$node instanceof DOMElement || $tag === '') {
            return $text;
        }

        $inline = in_array('_inline', $parentTags, true);

        if ($tag === 'a') {
            return self::convertAnchor($node, $text, $parentTags);
        }
        if ($tag === 'br') {
            return $inline ? ($text !== '' ? $text . ' ' : ' ') : "  \n" . $text;
        }
        if ($tag === 'code' || $tag === 'kbd' || $tag === 'samp') {
            return self::convertCode($text, $parentTags);
        }
        if ($tag === 'p') {
            return self::convertParagraph($text, $inline);
        }
        if ($tag === 'pre') {
            return self::convertPre($text, $inline);
        }
        if ($tag === 'blockquote') {
            return self::convertBlockquote($text, $inline);
        }
        if ($tag === 'q') {
            return '"' . $text . '"';
        }
        if ($tag === 'hr') {
            return "\n\n---\n\n";
        }
        if ($tag === 'ul' || $tag === 'ol') {
            return self::convertList($node, $text, $parentTags);
        }
        if ($tag === 'li') {
            return self::convertListItem($node, $text);
        }
        if ($tag === 'img') {
            return self::convertImage($node, $inline);
        }
        if ($tag === 'table') {
            return "\n\n" . self::trimUnicodeWhitespace($text) . "\n\n";
        }
        if ($tag === 'caption') {
            return self::trimUnicodeWhitespace($text) . "\n\n";
        }
        if ($tag === 'figcaption') {
            return "\n\n" . self::trimUnicodeWhitespace($text) . "\n\n";
        }
        if ($tag === 'td' || $tag === 'th') {
            return self::convertTableCell($node, $text);
        }
        if ($tag === 'tr') {
            return self::convertTableRow($node, $text);
        }
        if ($tag === 'dt') {
            return self::convertDefinitionTerm($text, $inline);
        }
        if ($tag === 'dd') {
            return self::convertDefinitionDescription($text, $inline);
        }
        if ($tag === 'div' || $tag === 'article' || $tag === 'section' || $tag === 'dl') {
            return self::convertBlockContainer($text, $inline);
        }
        if (self::isHeadingTag($tag)) {
            return self::convertHeading($text, $inline, (int) substr($tag, 1));
        }
        if ($tag === 'b' || $tag === 'strong') {
            return self::inlineMarkup('**', $text, $parentTags);
        }
        if ($tag === 'em' || $tag === 'i') {
            return self::inlineMarkup('*', $text, $parentTags);
        }
        if ($tag === 'del' || $tag === 's') {
            return self::inlineMarkup('~~', $text, $parentTags);
        }
        if ($tag === 'sub' || $tag === 'sup') {
            return self::inlineMarkup('', $text, $parentTags);
        }

        return $text;
    }

    /**
     * @param list<string> $parentTags
     */
    private static function textOf(DOMText $node, array $parentTags, bool $inLine): string
    {
        $text = $node->data;

        if (!in_array('pre', $parentTags, true)) {
            $text = preg_replace('/[\t \r\n]*[\r\n][\t \r\n]*/', "\n", $text) ?? $text;
            $text = preg_replace('/[\t ]+/', ' ', $text) ?? $text;
        }

        $previousSibling = $node->previousSibling;
        $nextSibling = $node->nextSibling;
        $parent = $node->parentNode;
        $parentTrimsInside = $parent instanceof DOMElement && self::removesWhitespaceInside($parent);

        if (self::removesWhitespaceOutside($previousSibling) || ($parentTrimsInside && $previousSibling === null)) {
            $text = ltrim($text, " \t\r\n");
        }
        if (self::removesWhitespaceOutside($nextSibling) || ($parentTrimsInside && $nextSibling === null)) {
            $text = self::rtrimUnicodeWhitespace($text);
        }
        if (!in_array('_noformat', $parentTags, true)) {
            $text = self::escapeBodyText($text);
            if (in_array('del', $parentTags, true) || in_array('s', $parentTags, true)) {
                $text = str_replace('~', '\~', $text);
            }
            $text = self::escapeBlockMarkers($text, $inLine);
        }

        return $text;
    }

    /** @return array{string, string, string} */
    private static function chomp(string $text): array
    {
        $prefix = $text !== '' && $text[0] === ' ' ? ' ' : '';
        $suffix = $text !== '' && $text[strlen($text) - 1] === ' ' ? ' ' : '';

        return [$prefix, $suffix, self::trimUnicodeWhitespace($text)];
    }

    /**
     * @param list<string> $parentTags
     */
    private static function inlineMarkup(string $markup, string $text, array $parentTags): string
    {
        if (in_array('_noformat', $parentTags, true)) {
            return $text;
        }
        [$prefix, $suffix, $text] = self::chomp($text);
        if ($text === '') {
            return '';
        }

        return $prefix . $markup . $text . $markup . $suffix;
    }

    /**
     * @param list<string> $parentTags
     */
    private static function convertAnchor(DOMNode $node, string $text, array $parentTags): string
    {
        if (!$node instanceof DOMElement) {
            return $text;
        }
        if (in_array('_noformat', $parentTags, true)) {
            return $text;
        }
        [$prefix, $suffix, $text] = self::chomp($text);
        if ($text === '') {
            return '';
        }
        $href = self::escapeUrl($node->getAttribute('href'));
        $titlePart = self::titleAttribute($node->getAttribute('title'));

        return $href !== '' ? $prefix . '[' . $text . '](' . $href . $titlePart . ')' . $suffix : $text;
    }

    private static function convertBlockquote(string $text, bool $inline): string
    {
        $text = trim($text, " \t\r\n");
        if ($inline) {
            return ' ' . $text . ' ';
        }
        if ($text === '') {
            return "\n";
        }
        $text = preg_replace_callback(
            '/^(.*)/m',
            static fn (array $match): string => $match[1] === '' ? '>' : '> ' . $match[1],
            $text,
        ) ?? $text;

        return "\n" . $text . "\n\n";
    }

    /** @param list<string> $parentTags */
    private static function convertCode(string $text, array $parentTags): string
    {
        if (in_array('_noformat', $parentTags, true)) {
            return $text;
        }
        [$prefix, $suffix, $text] = self::chomp(str_replace("\n", ' ', $text));
        if ($text === '') {
            return '';
        }

        $maxBackticks = self::longestBacktickRun($text);
        $delimiter = str_repeat('`', $maxBackticks + 1);
        if ($maxBackticks > 0) {
            $text = ' ' . $text . ' ';
        }

        return $prefix . $delimiter . $text . $delimiter . $suffix;
    }

    private static function convertBlockContainer(string $text, bool $inline): string
    {
        $text = self::trimUnicodeWhitespace($text);
        if ($inline) {
            return ' ' . $text . ' ';
        }

        return $text !== '' ? "\n\n" . $text . "\n\n" : '';
    }

    private static function convertParagraph(string $text, bool $inline): string
    {
        if ($inline) {
            return ' ' . trim($text, " \t\r\n") . ' ';
        }
        $text = trim($text, " \t\r\n");
        // wrap is disabled, so paragraph text is emitted as-is

        return $text !== '' ? "\n\n" . $text . "\n\n" : '';
    }

    private static function convertHeading(string $text, bool $inline, int $level): string
    {
        if ($inline) {
            return $text;
        }
        $level = max(1, min(6, $level));
        $text = self::trimUnicodeWhitespace($text);
        $text = preg_replace('/[\t \r\n]+/', ' ', $text) ?? $text;

        return "\n\n" . str_repeat('#', $level) . ' ' . $text . "\n\n";
    }

    private static function convertPre(string $text, bool $inline): string
    {
        if ($text === '') {
            return '';
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/^[ \n]*\n/', '', $text) ?? $text;
        $text = preg_replace('/[ \n]*$/', '', $text) ?? $text;
        $fence = str_repeat("\x60", max(3, self::longestBacktickRun($text) + 1));
        if ($inline) {
            return $fence . ' ' . str_replace("\n", ' ', $text) . ' ' . $fence;
        }

        return "\n\n" . $fence . "\n" . $text . "\n" . $fence . "\n\n";
    }

    private static function longestBacktickRun(string $text): int
    {
        $longest = 0;
        preg_match_all('/\x60+/', $text, $runs);
        foreach ($runs[0] as $run) {
            $longest = max($longest, strlen($run));
        }

        return $longest;
    }

    /** @param list<string> $parentTags */
    private static function convertList(DOMNode $node, string $text, array $parentTags): string
    {
        $nextBlockContent = self::nextBlockContentSibling($node);
        $nextIsList = $nextBlockContent instanceof DOMElement
            && in_array(strtolower($nextBlockContent->nodeName), ['ul', 'ol'], true);
        if (in_array('li', $parentTags, true)) {
            return "\n" . self::rtrimUnicodeWhitespace($text);
        }

        return "\n\n" . $text . ($nextBlockContent !== null && !$nextIsList ? "\n" : '');
    }

    private static function convertListItem(DOMNode $node, string $text): string
    {
        $text = self::trimUnicodeWhitespace($text);
        if ($text === '') {
            return "\n";
        }

        $parent = $node->parentNode;
        $parentTag = $parent instanceof DOMElement ? strtolower($parent->nodeName) : '';
        if ($parentTag === 'ol' && $parent instanceof DOMElement) {
            $start = 1;
            $startValue = $parent->getAttribute('start');
            if ($startValue !== '' && ctype_digit($startValue)) {
                $start = (int) $startValue;
            }
            $bullet = ($start + self::countPrecedingSiblings($node, 'li')) . '.';
        } else {
            // The upstream converter receives bullets="-" so every depth uses "-".
            $bullet = '-';
        }
        $bullet .= ' ';
        $bulletIndent = str_repeat(' ', strlen($bullet));

        $text = preg_replace_callback(
            '/^(.*)/m',
            static fn (array $match): string => $match[1] === '' ? '' : $bulletIndent . $match[1],
            $text,
        ) ?? $text;

        return $bullet . substr($text, strlen($bulletIndent)) . "\n";
    }

    private static function convertImage(DOMNode $node, bool $inline): string
    {
        if (!$node instanceof DOMElement) {
            return '';
        }
        $alt = self::escapeAttributeText($node->getAttribute('alt'));
        $alt = preg_replace_callback('/^(?=\^)|^ ?(?=\()/', static fn (array $match): string => $match[0] . '\\', $alt) ?? $alt;
        $src = $node->getAttribute('src');
        if ($inline || self::urlScheme($src) === 'data') {
            $alt = strtr($alt, ['*' => '\*', '_' => '\_']);
            $alt = preg_replace('/!(?= ?$)/', '\\\\!', $alt) ?? $alt;

            return self::escapeBlockMarkers($alt, false);
        }
        $src = self::escapeUrl($src);
        $title = $src === '' ? '' : self::titleAttribute($node->getAttribute('title'));

        return sprintf('![%s](%s%s)', $alt, $src, $title);
    }

    private static function convertTableCell(DOMElement $cell, string $text): string
    {
        $span = self::attributeSpan($cell);
        $text = str_replace("\n", ' ', self::trimUnicodeWhitespace($text));

        return ' ' . $text . str_repeat(' |', $span);
    }

    private static function convertTableRow(DOMElement $row, string $text): string
    {
        $cells = self::descendants($row, ['td', 'th']);
        $isFirstRow = $row->previousSibling === null;
        $parent = $row->parentNode;
        $parentTag = $parent instanceof DOMElement ? strtolower($parent->nodeName) : '';

        $allHeadings = true;
        foreach ($cells as $cell) {
            if (strtolower($cell->nodeName) !== 'th') {
                $allHeadings = false;
                break;
            }
        }
        $isHeadrow = $allHeadings
            || ($parentTag === 'thead'
                && $parent instanceof DOMElement
                && count(self::descendants($parent, ['tr'])) === 1);
        $grandparent = $parent?->parentNode;
        $isHeadRowMissing = ($isFirstRow && $parentTag !== 'tbody')
            || ($isFirstRow
                && $parentTag === 'tbody'
                && count(self::descendants($grandparent, ['thead'])) < 1);

        $fullSpan = 0;
        foreach ($cells as $cell) {
            $fullSpan += self::attributeSpan($cell);
        }

        $overline = '';
        $underline = '';
        if ($isHeadrow && $isFirstRow) {
            $underline = '| ' . implode(' | ', array_fill(0, $fullSpan, '---')) . ' |' . "\n";
        } elseif (
            $isHeadRowMissing
            || ($isFirstRow
                && ($parentTag === 'table'
                    || ($parentTag === 'tbody' && $parent instanceof DOMElement && $parent->previousSibling === null)))
        ) {
            $overline = '| ' . implode(' | ', array_fill(0, $fullSpan, '')) . ' |' . "\n";
            $overline .= '| ' . implode(' | ', array_fill(0, $fullSpan, '---')) . ' |' . "\n";
        }

        return $overline . '|' . $text . "\n" . $underline;
    }

    private static function convertDefinitionTerm(string $text, bool $inline): string
    {
        $text = self::trimUnicodeWhitespace($text);
        $text = preg_replace('/[\t \r\n]+/', ' ', $text) ?? $text;
        if ($inline) {
            return ' ' . $text . ' ';
        }
        if ($text === '') {
            return "\n";
        }

        return "\n\n" . $text . "\n";
    }

    private static function convertDefinitionDescription(string $text, bool $inline): string
    {
        $text = self::trimUnicodeWhitespace($text);
        if ($inline) {
            return ' ' . $text . ' ';
        }
        if ($text === '') {
            return "\n";
        }
        $text = preg_replace_callback(
            '/^(.*)/m',
            static fn (array $match): string => $match[1] === '' ? '' : '    ' . $match[1],
            $text,
        ) ?? $text;
        $text = ':' . substr($text, 1);

        return $text . "\n";
    }

    /**
     * Python's newline-collapsing pass across child element boundaries.
     *
     * @param list<string> $childStrings
     */
    private static function collapseBoundaryNewlines(array $childStrings): string
    {
        $updated = [''];
        foreach ($childStrings as $childString) {
            preg_match('/\A(\n*)((?:.*[^\n])?)(\n*)\z/s', $childString, $matches);
            $leading = (string) ($matches[1] ?? '');
            $content = (string) ($matches[2] ?? '');
            $trailing = (string) ($matches[3] ?? '');
            $last = (string) $updated[count($updated) - 1];
            if ($last !== '' && $leading !== '') {
                $previousTrailing = (string) array_pop($updated);
                $count = min(2, max(strlen($previousTrailing), strlen($leading)));
                $leading = str_repeat("\n", $count);
            }
            array_push($updated, $leading, $content, $trailing);
        }

        return implode('', $updated);
    }

    private static function ignoresNode(DOMNode $node, bool $containerRemovesWhitespaceInside): bool
    {
        if ($node instanceof DOMComment || $node instanceof DOMDocumentType) {
            return true;
        }
        if (!$node instanceof DOMText) {
            return false; // tags are always processed
        }
        if (self::trimUnicodeWhitespace($node->data) !== '') {
            return false; // non-whitespace text nodes are always processed
        }
        $previousSibling = $node->previousSibling;
        $nextSibling = $node->nextSibling;
        if ($containerRemovesWhitespaceInside && ($previousSibling === null || $nextSibling === null)) {
            return true;
        }

        return self::removesWhitespaceOutside($previousSibling)
            || self::removesWhitespaceOutside($nextSibling);
    }

    private static function removesWhitespaceOutside(?DOMNode $node): bool
    {
        if (!$node instanceof DOMElement) {
            return false;
        }

        return self::removesWhitespaceInside($node) || strtolower($node->nodeName) === 'pre';
    }

    private static function removesWhitespaceInside(?DOMNode $node): bool
    {
        if (!$node instanceof DOMElement) {
            return false;
        }
        $tag = strtolower($node->nodeName);

        return self::isHeadingTag($tag) || in_array($tag, self::BLOCK_WHITESPACE_TAGS, true);
    }

    private static function isHeadingTag(string $tag): bool
    {
        return preg_match(self::HEADING_PATTERN, $tag) === 1;
    }

    private static function nextBlockContentSibling(DOMNode $node): ?DOMNode
    {
        $current = $node->nextSibling;
        while ($current !== null) {
            if (self::isBlockContentNode($current)) {
                return $current;
            }
            $current = $current->nextSibling;
        }

        return null;
    }

    private static function isBlockContentNode(DOMNode $node): bool
    {
        if ($node instanceof DOMText) {
            return self::trimUnicodeWhitespace($node->data) !== '';
        }

        return !$node instanceof DOMComment
            && !$node instanceof DOMDocumentType;
    }

    private static function hasPreAncestor(DOMNode $node): bool
    {
        for ($current = $node->parentNode; $current !== null; $current = $current->parentNode) {
            if ($current instanceof DOMElement && strtolower($current->nodeName) === 'pre') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<non-empty-string> $tags
     * @return list<DOMElement>
     */
    private static function descendants(?DOMNode $parent, array $tags): array
    {
        $found = [];
        if (!$parent instanceof DOMElement && !$parent instanceof DOMDocument) {
            return $found;
        }
        foreach ($tags as $tag) {
            foreach ($parent->getElementsByTagName($tag) as $element) {
                if ($element instanceof DOMElement) {
                    $found[] = $element;
                }
            }
        }

        return $found;
    }

    private static function countPrecedingSiblings(DOMNode $node, string $tag): int
    {
        $count = 0;
        for (
            $current = $node->previousSibling;
            $current !== null;
            $current = $current->previousSibling
        ) {
            if ($current instanceof DOMElement && strtolower($current->nodeName) === $tag) {
                $count++;
            }
        }

        return $count;
    }

    private static function attributeSpan(DOMElement $cell): int
    {
        $value = $cell->getAttribute('colspan');
        if (ctype_digit($value)) {
            return (int) min(1000, max(1, (int) $value));
        }

        return 1;
    }

    /** Follow the URL parser's handling of invisible characters before identifying the scheme. */
    private static function urlScheme(string $url): string
    {
        $visible = preg_replace('/\A[\p{Cc}\p{Cf}\p{Z}]+/u', '', $url) ?? $url;
        $visible = str_replace(["\t", "\r", "\n"], '', $visible);
        if (preg_match('/\A([a-zA-Z][a-zA-Z0-9+.-]*):/', $visible, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return '';
    }

    private static function escapeUrl(string $url): string
    {
        $url = trim(str_replace(["\t", "\r", "\n"], '', $url), "\x00..\x20");
        if (preg_match('/\A(?:(?:https?|ftp|wss?|file):|(?![a-z][a-z0-9+.-]*:))/i', $url) === 1) {
            $pathLength = strcspn($url, '?#');
            $url = str_replace('\\', '/', substr($url, 0, $pathLength)) . substr($url, $pathLength);
        }

        return preg_replace_callback(
            '/[\s\p{Z}\p{Cc}\x{FEFF}()<>"\x{005c}\x27\x60]/u',
            static fn (array $match): string => rawurlencode($match[0]),
            $url,
        ) ?? $url;
    }

    private static function escapeBodyText(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '[' => '\[', ']' => '\]', "\x60" => "\\\x60", '*' => '\*', '_' => '\_', '<' => '&lt;']);
    }

    private static function escapeAttributeText(string $text): string
    {
        $text = preg_replace('/[\s\p{Z}\p{Cc}\x{FEFF}]+/u', ' ', $text) ?? $text;
        $text = strtr($text, ['\\' => '\\\\', '[' => '\[', ']' => '\]', "\x60" => "\\\x60", '~' => '\~', '<' => '&lt;', '>' => '&gt;']);

        return str_replace(['\](', '\] ('], ['\]\(', '\] \('], $text);
    }

    private static function titleAttribute(string $title): string
    {
        return $title === '' ? '' : ' "' . str_replace('"', '\"', self::escapeAttributeText($title)) . '"';
    }

    private static function escapeBlockMarkers(string $text, bool $inLine): string
    {
        return preg_replace_callback(
            self::BLOCK_MARKER,
            static fn (array $marker): string => $marker[0][0] . ($inLine && $marker[0][1] === 0 ? '' : '\\'),
            $text,
            flags: PREG_OFFSET_CAPTURE,
        ) ?? $text;
    }

    private static function removeNode(DOMNode $node): void
    {
        $parent = $node->parentNode;
        if ($parent !== null) {
            $parent->removeChild($node);
        }
    }

    /** Replace the element with its own children, keeping their order. */
    private static function unwrapElement(DOMElement $element): void
    {
        $parent = $element->parentNode;
        if (!$parent instanceof DOMNode) {
            return;
        }
        $children = iterator_to_array($element->childNodes, false);
        foreach ($children as $child) {
            if ($child instanceof DOMComment) {
                continue;
            }
            $parent->insertBefore($child, $element);
        }
        self::removeNode($element);
    }

    /** Python's `rstrip()`: removes trailing whitespace including NBSP. */
    private static function rtrimUnicodeWhitespace(string $text): string
    {
        $trimmed = preg_replace('/[\s\x{00A0}]+$/u', '', $text);

        return is_string($trimmed) ? $trimmed : rtrim($text);
    }

    /** Python's `strip()`: removes surrounding whitespace including NBSP. */
    private static function trimUnicodeWhitespace(string $text): string
    {
        $trimmed = preg_replace('/\A[\s\x{00A0}]+|[\s\x{00A0}]+\z/u', '', $text);

        return is_string($trimmed) ? $trimmed : trim($text);
    }
}
