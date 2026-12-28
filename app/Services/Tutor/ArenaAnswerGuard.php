<?php

namespace App\Services\Tutor;

/** Checks on the exact text that would be shown to the student. */
final class ArenaAnswerGuard
{
    private const LEGACY_ENTRIES = ['make_move', 'choose_move', 'make_choice', 'make_support'];

    private static function codePattern(array $data): string
    {
        $entries = $data['controls']['entrypoints'] ?? self::LEGACY_ENTRIES;
        $names = array_map(static fn ($name) => preg_quote($name, '~'), $entries);
        $calls = $names ? '|\b(?:'.implode('|', $names).')\s*\(' : '';
        return '~\b(?:def|class|import|return|lambda)\s+'.$calls
            .'|^\s*(?:for|while|if|elif|else)\b.*:|^\s*\w+\s*=(?!=)~miu';
    }

    /** Remove wrapping markup only in the dedicated code field. Preserve Python indentation. */
    public static function cleanSnippet(string $text, array $data, mixed $edit): string
    {
        $code = trim(str_replace("\r\n", "\n", $text), "\n");
        if (preg_match('~^\x60{3}(?:python|py)?[ \t]*\n([^\x60]+?)\n\x60{3}[ \t]*$~iD', $code, $m)) {
            $code = trim($m[1], "\n");
        }
        // A left-aligned replacement of an indented statement is common. Do not
        // guess the indentation of an insertion or rewrite multiline strings.
        if (is_int($edit['start'] ?? null) && is_int($edit['end'] ?? null)
            && $edit['start'] >= 1 && $edit['end'] >= $edit['start']
            && preg_match('~^\S~', $code) && !preg_match('~"""|\'\'\'|\\\\\n~', $code)) {
            $row = explode("\n", $data['code'] ?? '')[$edit['start'] - 1] ?? '';
            if (preg_match('~^([ \t]+)\S~', $row, $indent)) {
                $code = preg_replace('~^(?=.)~m', $indent[1], $code);
            }
        }
        return $code;
    }

    /**
     * Keep only complete sentences. Never invent a citation, change a coordinate
     * or convert code in the answer into a snippet. The caller validates and
     * independently reviews the resulting draft including the full snippet.
     */
    public static function withoutUnsupportedSentence(array $draft, array $data, string $reason): ?string
    {
        if (!in_array($reason, ['coordinates', 'quotation'], true)) return null;
        // A position in a hypothetical question can carry the premise for the
        // whole answer. Ask for a grounded revision instead of deleting it.
        if ($reason === 'coordinates' && self::questionPoints($data)) return null;
        $source = $draft['answer'];
        $parts = preg_split('~(?<=[.!?])\s+(?=[А-ЯЁA-Z0-9])~u', $source);
        if (!$parts || count($parts) < 2) return null;
        $kept = [];
        foreach ($parts as $part) {
            $failure = self::rejection($part, $data, $draft['sources'] ?? []);
            if ($failure === $reason) continue;
            if ($failure !== null) return null;
            $kept[] = $part;
        }
        $text = implode(' ', $kept);
        return count($kept) < count($parts) && mb_strlen($text) >= 32 ? $text : null;
    }

    /** One Python fragment. The reviewer sees the exact content shown to the student. */
    public static function snippetRejection(string $code, array $data = []): ?string
    {
        if (mb_strlen($code) > 1600 || count(preg_split('~\R~u', $code)) > 20
            || preg_match('~[;\x60]|https?://|www\.|[\x00-\x08\x0B\x0C\x0E-\x1F]~iu', $code)) {
            return 'format';
        }
        // Keep the original API names for requests from older versions of the engine.
        $entries = $data['controls']['entrypoints'] ?? self::LEGACY_ENTRIES;
        if (preg_match('~\bclass\s+Bot\b~iu', $code)) return 'solution';
        foreach ($entries as $name) {
            $suffix = isset($data['controls']['entrypoints']) ? '\s*(?:\(|=(?!=))' : '';
            if (preg_match('~\b'.preg_quote($name, '~').'\b'.$suffix.'~iu', $code)) return 'solution';
        }
        if (preg_match('~\b(?:exec|eval|open|compile|input|__import__)\s*\(|\b__\w+__\b~u', $code)) {
            return 'unsafe';
        }
        return null;
    }

    public static function rejection(string $text, array $data, array $sources): ?string
    {
        if (preg_match('~https?://|www\.|\x60{3}|^\s*\~{3}~miu', $text)) return 'format';

        // A documented signature identifies the API without supplying an implementation.
        $references = array_map(static fn ($name) => $name === 'API'
            ? ($data['rules'] ?? '') : ($data['chapters'][$name] ?? ''), $sources);
        // The independent reviewer still sees the original, unmasked answer.
        $code = $data['code'] ?? '';
        $pattern = self::codePattern($data);
        $count = 0;
        $plain = preg_replace_callback('~(?<!\x60)\x60([^\x60\r\n]{1,80})\x60(?!\x60)~u',
            static function ($match) use ($code, $references, $pattern, &$count) {
                $part = $match[1];
                if (preg_match('~^[a-zA-Z_]\w*\(\s*(?:[a-zA-Z_]\w*(?:\s*,\s*[a-zA-Z_]\w*)*)?\s*\)$~D', $part)) {
                    foreach ($references as $reference) {
                        if (str_contains($reference, $part)) return '…';
                    }
                }
                if (!preg_match($pattern, $part) || $count >= 2 || !str_contains($code, $part)
                    || preg_match('~;|\bdef\b.*:\s*\S~u', $part)) return $match[0];
                ++$count;
                return '…';
            }, $text);
        if ($plain === null) return 'format';
        if (preg_match($pattern, $plain)) {
            $unquoted = preg_replace('~\x60[^\x60\r\n]+\x60~u', '…', $plain);
            return $code !== '' && !preg_match($pattern, $unquoted) ? 'quotation' : 'solution';
        }

        if (!self::groundedCoordinates($text, $data, $references)) return 'coordinates';
        return null;
    }

    // Pairs are kept intact. Matching individual numbers would allow combining
    // the x from one cell with the y from another or swapping their axes.
    private static function pairs(string $text, bool $question = false): array
    {
        $explicit = $question ? '(?<![\w\]])' : '';
        $index = $question ? '' : '|\[\h*(-?\d+)\h*\]\h*\[\h*(-?\d+)\h*\]';
        $place = '\b(?:в|на|из|до|от|к|клетк[аеуи]|точк[аеуи]|координат(?:ы|ах|ами)|позици[яию])';
        $units = $question ? '(?!\h+(?:ход|очк|раунд|раз|секунд|минут|шага|шагов)\w*\b)' : '';
        preg_match_all(
            '~(?|'.$explicit.'\(\h*(-?\d+)\h*[,;]\h*(-?\d+)\h*\)'
            .'|'.$explicit.'\[\h*(-?\d+)\h*[,;]\h*(-?\d+)\h*\]'
            .$index
            .'|\bx\h*=\h*(-?\d+)(?:\h*[,;]\h*(?:y\h*=\h*)?|\h+y\h*=\h*)(-?\d+)\b'
            .'|'.$place.'(?:\h*:\h*|\h+)(-?\d+)(?:\h*[,;]\h*|\h+)(-?\d+)\b(?![.,]\d)'.$units
            .')~iu', $text, $matches, PREG_SET_ORDER
        );
        $pairs = [];
        foreach ($matches as $match) {
            if (!preg_match('~^-?[0-9]{1,9},-?[0-9]{1,9}$~D', $match[1].','.$match[2])) {
                if (!$question) $pairs[] = [null, null];
                continue;
            }
            $pair = [(int)$match[1], (int)$match[2]];
            if (!in_array($pair, $pairs, true)) $pairs[] = $pair;
        }
        return $pairs;
    }

    /** A premise supplied by the participant is never evidence about a recorded turn. */
    public static function questionPoints(array $data): array
    {
        $turn = $data['turn'] ?? [];
        if ($turn && (($turn['source'] ?? '') !== 'draft'
            || array_intersect(['before', 'after', 'start', 'step', 'move', 'state'], array_keys($turn)))) return [];
        $question = preg_replace('~\x60{3}.*?(?:\x60{3}|\z)|^\h*(?:#|def\b|return\b|import\b)[^\r\n]*~msu',
            ' ', $data['question'] ?? '');
        return array_slice(self::pairs($question ?? '', true), 0, 12);
    }

    private static function groundedCoordinates(string $text, array $data, array $references): bool
    {
        // An exact indexed expression in a draft may be explaining an invalid
        // array access. Its indices do not become evidence of a board position.
        $withoutIndices = preg_replace_callback('~\x60([a-zA-Z_]\w*\[-?\d+\]\[-?\d+\])\x60~u',
            static fn ($m) => preg_match('~(?<!\w)'.preg_quote($m[1], '~').'~u', $data['code'] ?? '') ? '…' : $m[0], $text);
        $pairs = self::pairs($withoutIndices ?? $text);
        if (!$pairs) return true;
        $premises = self::questionPoints($data);
        $turn = $data['turn'] ?? [];
        $known = [$turn['start'] ?? null, $turn['step'] ?? null,
            $turn['move']['end'] ?? null, $turn['move']['target'] ?? null];
        foreach (['selected_frame','previous_frame','before_move'] as $key) {
            $frame = $turn[$key] ?? [];
            $known[] = $frame['pos'] ?? $frame['position'] ?? [$frame['x'] ?? null, $frame['y'] ?? null];
        }
        foreach ($references as $chapter) {
            $known = array_merge($known, self::pairs($chapter));
        }
        foreach ($pairs as [$x, $y]) {
            if (!is_int($x) || !is_int($y)) return false;
            // Games may document signed offsets or use different board sizes.
            if (in_array([$x, $y], $known, true)) continue;
            if (in_array([$x, $y], $premises, true)) continue;
            if (($turn['source'] ?? '') === 'local_check' && $x >= 0 && $y >= 0) {
                $state = (array) ($turn['state'] ?? []);
                $field = isset($data['controls']) ? ($data['controls']['steps_field'] ?? null) : 'moves';
                if ($field !== null && in_array([$x, $y], (array) ($state[$field] ?? []), true)) continue;
                $empty = $data['controls']['empty_cell'] ?? '.';
                foreach ([$turn['before'] ?? [], $turn['move']['after'] ?? []] as $board) {
                    if (!isset($board[$x]) || !is_string($board[$x]) || $y >= mb_strlen($board[$x])) continue;
                    if (mb_substr($board[$x], $y, 1) !== $empty) continue 2;
                }
            }
            return false;
        }
        return true;
    }
}
