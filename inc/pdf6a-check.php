<?php
declare(strict_types=1);
/*
 * inc/pdf6a-check.php: is this upload our Form 6A with answers filled in, and
 * nothing else?
 *
 * report-email.php sends a PDF to any address the visitor types, from the
 * union's account. It must only ever send the 6A. The page fills the form with
 * pdf.js, which appends one incremental update to the original file. So a
 * genuine upload is:
 *
 *   1. forms/worksafebc-form-6a.pdf, byte for byte, then
 *   2. new versions of the form's own field objects (same ids, same positions
 *      on the page, form-field keys only), then
 *   3. new appearance streams those fields point to, then
 *   4. optionally, the member's signature: one ink mark (strokes only) inside
 *      the form's "Worker's signature" box, its appearance stream, and that
 *      page with the mark added to its list and nothing else changed, then
 *   5. one cross-reference stream that chains to the original, names the same
 *      catalog, and lists exactly the objects in the update at their real
 *      offsets.
 *
 * This file reads the update token by token (names with #xx escapes are
 * decoded before any comparison) and accepts only that shape. It does not
 * search for bad words; it checks the whole structure against what a fill
 * produces. Anything it does not understand is a rejection.
 *
 * What a caller can still do: put their own words, or their own drawing, in
 * the 6A's own boxes. That is the same as filling the form by hand.
 *
 * forms/worksafebc-form-6a.fields.json holds the form's field objects, each
 * widget's rectangle and each field's own /AA actions (in pdf6aCanon form), read from the PDF with pdf.js (a fill of every field,
 * then each updated object that is not a widget is a field parent). It
 * belongs to that exact PDF, whose sha1 it records: replace both together.
 */

final class Pdf6aParser {
    /** @var string */ private $s;
    /** @var int */ public $i = 0;
    public function __construct(string $s, int $start = 0) { $this->s = $s; $this->i = $start; }

    public function eof(): bool { $this->ws(); return $this->i >= strlen($this->s); }

    /** Whitespace only. A comment anywhere but the final %%EOF is refused. */
    public function ws(): void {
        $n = strlen($this->s);
        while ($this->i < $n && strpos("\x00\t\n\x0c\r ", $this->s[$this->i]) !== false) $this->i++;
    }
    public function peekWord(string $w): bool {
        $this->ws();
        if (substr($this->s, $this->i, strlen($w)) !== $w) return false;
        $next = $this->s[$this->i + strlen($w)] ?? ' ';
        return !ctype_alnum($next);
    }
    public function word(string $w): void {
        if (!$this->peekWord($w)) throw new RuntimeException("expected $w at {$this->i}");
        $this->i += strlen($w);
    }
    public function int(): int {
        $this->ws();
        if (!preg_match('/\G\d{1,10}/', $this->s, $m, 0, $this->i)) throw new RuntimeException("expected integer at {$this->i}");
        $this->i += strlen($m[0]);
        return (int)$m[0];
    }

    /** One value: ['dict', [k => v]], ['array', [...]], ['ref', n], ['name', s], ['num', s], ['str'], ['bool'], ['null']. */
    public function value(int $depth = 0): array {
        if ($depth > 20) throw new RuntimeException('too deep');
        $this->ws();
        $s = $this->s; $n = strlen($s);
        if ($this->i >= $n) throw new RuntimeException('unexpected end');
        $c = $s[$this->i];
        if ($c === '<' && ($s[$this->i + 1] ?? '') === '<') {
            $this->i += 2; $d = [];
            while (true) {
                $this->ws();
                if (substr($s, $this->i, 2) === '>>') { $this->i += 2; return ['dict', $d]; }
                $k = $this->value($depth + 1);
                if ($k[0] !== 'name') throw new RuntimeException("dict key not a name at {$this->i}");
                if (array_key_exists($k[1], $d)) throw new RuntimeException('duplicate key ' . $k[1]);
                $d[$k[1]] = $this->value($depth + 1);
            }
        }
        if ($c === '[') {
            $this->i++; $a = [];
            while (true) {
                $this->ws();
                if (($s[$this->i] ?? '') === ']') { $this->i++; return ['array', $a]; }
                $a[] = $this->value($depth + 1);
            }
        }
        if ($c === '(') {
            $this->i++; $lvl = 1;
            while ($this->i < $n) {
                $ch = $s[$this->i++];
                if ($ch === '\\') { $this->i++; continue; }
                if ($ch === '(') $lvl++;
                elseif ($ch === ')' && --$lvl === 0) return ['str'];
            }
            throw new RuntimeException('unterminated string');
        }
        if ($c === '<') {
            if (!preg_match('/\G<[0-9A-Fa-f\s]*>/', $s, $m, 0, $this->i)) throw new RuntimeException('bad hex string');
            $this->i += strlen($m[0]);
            return ['str'];
        }
        if ($c === '/') {
            if (!preg_match('/\G\/([^\x00\t\n\x0c\r \/<>\[\]()%{}]*)/', $s, $m, 0, $this->i)) throw new RuntimeException('bad name');
            $this->i += strlen($m[0]);
            $name = preg_replace_callback('/#([0-9A-Fa-f]{2})/', function ($h) { return chr(hexdec($h[1])); }, $m[1]);
            if (strpos($name, '#') !== false) throw new RuntimeException('bad name escape');
            return ['name', $name];
        }
        if (preg_match('/\G(\d+)\s+(\d+)\s+R(?![A-Za-z0-9])/', $s, $m, 0, $this->i)) {
            $this->i += strlen($m[0]);
            if ($m[2] !== '0') throw new RuntimeException('non-zero generation');
            return ['ref', (int)$m[1]];
        }
        if (preg_match('/\G[+-]?(\d+\.?\d*|\.\d+)/', $s, $m, 0, $this->i)) {
            $this->i += strlen($m[0]);
            return ['num', $m[0]];
        }
        foreach (['true' => 'bool', 'false' => 'bool', 'null' => 'null'] as $w => $t) {
            if ($this->peekWord($w)) { $this->i += strlen($w); return [$t]; }
        }
        throw new RuntimeException("unexpected byte at {$this->i}");
    }

    /** Raw stream bytes after a stream dictionary with a direct /Length. */
    public function streamBody(array $dict): string {
        $len = $dict['Length'] ?? null;
        if (!$len || $len[0] !== 'num' || !ctype_digit($len[1])) throw new RuntimeException('stream length must be direct');
        $this->word('stream');
        if (substr($this->s, $this->i, 2) === "\r\n") $this->i += 2;
        elseif (($this->s[$this->i] ?? '') === "\n") $this->i += 1;
        else throw new RuntimeException('bad stream start');
        $body = substr($this->s, $this->i, (int)$len[1]);
        if (strlen($body) !== (int)$len[1]) throw new RuntimeException('short stream');
        $this->i += (int)$len[1];
        $this->word('endstream');
        return $body;
    }
}

/** The form's field ids and widget rectangles, from the .fields.json beside it. */
function pdf6aFields(string $formPath): ?array {
    $j = @file_get_contents(preg_replace('/\.pdf$/', '.fields.json', $formPath));
    $d = $j === false ? null : json_decode($j, true);
    return is_array($d) && isset($d['widgets'], $d['parents'], $d['actions']) ? $d : null;
}

/** Every reference anywhere in a value. */
function pdf6aRefs(array $v): array {
    if ($v[0] === 'ref') return [$v[1]];
    if ($v[0] === 'dict' || $v[0] === 'array') {
        $out = [];
        foreach ($v[1] as $x) $out = array_merge($out, pdf6aRefs($x));
        return $out;
    }
    return [];
}

function pdf6aName(?array $v): ?string { return $v && $v[0] === 'name' ? $v[1] : null; }

/** A value as one comparable string: names decoded, dictionary keys sorted. */
function pdf6aCanon(array $v): string {
    switch ($v[0]) {
        case 'dict':
            $d = $v[1]; ksort($d, SORT_STRING);
            $out = [];
            foreach ($d as $k => $x) $out[] = '/' . bin2hex((string)$k) . ' ' . pdf6aCanon($x);
            return '<<' . implode(' ', $out) . '>>';
        case 'array': return '[' . implode(' ', array_map('pdf6aCanon', $v[1])) . ']';
        case 'ref':   return $v[1] . 'R';
        case 'name':  return '/' . bin2hex($v[1]);
        case 'num':   return (string)(float)$v[1];
        default:      return $v[0];                 // strings are encrypted bytes: never compared
    }
}

/**
 * Parse the original form's last cross-reference stream: its offset, /Size,
 * and the /Root, /Info and /Encrypt it names.
 */
function pdf6aOriginal(string $form): array {
    if (!preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $form, $m)) throw new RuntimeException('form has no startxref');
    $p = new Pdf6aParser($form, (int)$m[1]);
    $p->int(); $p->int(); $p->word('obj');
    $d = $p->value();
    if ($d[0] !== 'dict' || pdf6aName($d[1]['Type'] ?? null) !== 'XRef') throw new RuntimeException('form xref not a stream');
    $ref = function ($k) use ($d) { $v = $d[1][$k] ?? null; return $v && $v[0] === 'ref' ? $v[1] : null; };
    return ['startxref' => (int)$m[1], 'size' => (int)$d[1]['Size'][1],
            'root' => $ref('Root'), 'info' => $ref('Info'), 'encrypt' => $ref('Encrypt')];
}

/** True only for the 6A with field values appended, as pdf.js writes it. $signed: whether it carries the signature. */
function pdf6aIsFilledForm(string $pdf, string $formPath, ?bool &$signed = null): bool {
    $signed = false;
    try {
        $form = @file_get_contents($formPath);
        $fields = pdf6aFields($formPath);
        if ($form === false || !$fields) return false;
        $flen = strlen($form);
        if (strlen($pdf) <= $flen || strlen($pdf) - $flen > 512 * 1024) return false;
        if (strncmp($pdf, $form, $flen) !== 0) return false;
        $orig = pdf6aOriginal($form);
        $size = $orig['size'];

        // Read the whole update: objects, then startxref, then %%EOF, nothing else.
        $p = new Pdf6aParser($pdf, $flen);
        $objs = [];                                     // num => ['at' => offset, 'dict' => [...], 'stream' => bytes|null]
        $startxref = null;
        while (true) {
            $p->ws();
            if ($p->peekWord('startxref')) {
                $p->word('startxref');
                $startxref = $p->int();
                $p->ws();
                $rest = substr($pdf, $p->i);
                if (!preg_match('/^%%EOF[\r\n]*$/', $rest)) return false;
                break;
            }
            $at = $p->i;
            $num = $p->int();
            if ($p->int() !== 0) return false;
            $p->word('obj');
            $d = $p->value();
            if ($d[0] !== 'dict' || isset($objs[$num])) return false;
            $body = null;
            if ($p->peekWord('stream')) $body = $p->streamBody($d[1]);
            $p->word('endobj');
            $objs[$num] = ['at' => $at, 'dict' => $d[1], 'stream' => $body];
        }

        // The cross-reference stream: the last object, chaining to the original.
        $xnum = array_key_last($objs);
        $x = $objs[$xnum] ?? null;
        if (!$x || $x['stream'] === null || $startxref !== $x['at']) return false;
        $xd = $x['dict'];
        if (pdf6aName($xd['Type'] ?? null) !== 'XRef') return false;
        $refOf = function ($k) use ($xd) { $v = $xd[$k] ?? null; return $v && $v[0] === 'ref' ? $v[1] : null; };
        if ((int)($xd['Prev'][1] ?? -1) !== $orig['startxref']) return false;
        if ($refOf('Root') !== $orig['root'] || $refOf('Encrypt') !== $orig['encrypt'] || $refOf('Info') !== $orig['info']) return false;
        foreach (array_keys($xd) as $k) {
            if (!in_array($k, ['Type', 'Size', 'Index', 'W', 'Prev', 'Root', 'Info', 'Encrypt', 'ID', 'Filter', 'Length'], true)) return false;
        }
        $filter = $xd['Filter'] ?? null;
        if ($filter && pdf6aName($filter) !== 'FlateDecode') return false;
        // A real update lists about a hundred objects at four bytes each. Cap the
        // output so a small compressed bomb cannot run the worker out of memory.
        if (strlen($x['stream']) > 16384) return false;
        $data = $filter ? @gzuncompress($x['stream'], 65536) : $x['stream'];
        if ($data === false || strlen($data) > 65536) return false;
        $w = array_map(function ($v) { return (int)$v[1]; }, $xd['W'][1] ?? []);
        if (count($w) !== 3 || $w[0] > 1 || $w[1] < 1 || $w[1] > 4 || $w[2] > 2) return false;
        $index = array_map(function ($v) { return (int)$v[1]; }, $xd['Index'][1] ?? [0, (int)($xd['Size'][1] ?? 0)]);
        if (count($index) % 2 || count($index) > 400) return false;
        for ($k = 1; $k < count($index); $k += 2) if ($index[$k] < 0 || $index[$k] > 2000) return false;
        $rowLen = array_sum($w); $pos = 0; $listed = [];
        for ($k = 0; $k < count($index); $k += 2) {
            for ($n = $index[$k]; $n < $index[$k] + $index[$k + 1]; $n++) {
                $row = substr($data, $pos, $rowLen); $pos += $rowLen;
                if (strlen($row) !== $rowLen) return false;
                $field = function ($from, $len) use ($row) { $v = 0; for ($b = 0; $b < $len; $b++) $v = ($v << 8) | ord($row[$from + $b]); return $v; };
                $type = $w[0] ? $field(0, $w[0]) : 1;
                if ($type !== 1 || !isset($objs[$n]) || $field($w[0], $w[1]) !== $objs[$n]['at'] || ($w[2] && $field($w[0] + $w[1], $w[2]) !== 0)) return false;
                $listed[$n] = true;
            }
        }
        if ($pos !== strlen($data)) return false;
        foreach (array_keys($objs) as $n) if ($n !== $xnum && !isset($listed[$n])) return false;
        if ((int)($xd['Size'][1] ?? 0) <= max(array_keys($objs))) return false;

        // New objects: appearance streams only, referenced only from /AP; and
        // at most one signature mark, checked below.
        $appearance = [];
        $inks = [];
        foreach ($objs as $n => $o) {
            if ($n === $xnum || $n < $size) continue;
            $d = $o['dict'];
            if ($o['stream'] === null && pdf6aName($d['Subtype'] ?? null) === 'Ink') { $inks[$n] = $d; continue; }
            if ($o['stream'] === null || pdf6aName($d['Subtype'] ?? null) !== 'Form') return false;
            foreach ($d as $k => $v) {
                if (!in_array($k, ['Type', 'Subtype', 'FormType', 'BBox', 'Matrix', 'Resources', 'Length', 'Filter'], true)) return false;
            }
            if (isset($d['Type']) && pdf6aName($d['Type']) !== 'XObject') return false;
            if (isset($d['Filter']) && pdf6aName($d['Filter']) !== 'FlateDecode') return false;
            if (isset($d['Resources'])) {
                if ($d['Resources'][0] !== 'dict') return false;
                foreach ($d['Resources'][1] as $k => $v) if (!in_array($k, ['Font', 'ProcSet'], true)) return false;
            }
            foreach (pdf6aRefs(['dict', $d]) as $r) if ($r >= $size) return false;
            $appearance[$n] = true;
        }

        // The signature: one ink mark, strokes only, inside the signature box.
        $sig = $fields['signature'] ?? null;
        if (count($inks) > 1 || ($inks && !$sig)) return false;
        $inkNum = null;
        foreach ($inks as $n => $d) {
            if (!pdf6aSignatureOk($d, $sig, $appearance)) return false;
            $inkNum = $n;
        }

        // Updated originals: the form's own fields only, same place on the page.
        $allowed = ['Type', 'Subtype', 'Rect', 'F', 'P', 'Parent', 'Kids', 'T', 'TU', 'TM', 'FT', 'Ff',
                    'V', 'DV', 'DA', 'Q', 'MaxLen', 'Opt', 'AP', 'AS', 'MK', 'M', 'AA', 'BS', 'Border', 'H', 'NM', 'StructParent'];
        foreach ($objs as $n => $o) {
            if ($n === $xnum || $n >= $size) continue;
            $d = $o['dict'];
            // The signature's page: its mark added last to its list, nothing else.
            if ($sig && $n === (int)$sig['page']) {
                if ($inkNum === null || $o['stream'] !== null) return false;
                $annots = $d['Annots'] ?? null;
                if (!$annots || $annots[0] !== 'array') return false;
                $got = [];
                foreach ($annots[1] as $v) { if ($v[0] !== 'ref') return false; $got[] = $v[1]; }
                if ($got !== array_merge($sig['annots'], [$inkNum])) return false;
                unset($d['Annots']);
                if (pdf6aCanon(['dict', $d]) !== $sig['pageCanon']) return false;
                $inkNum = -1;                           // placed
                continue;
            }
            $isWidget = isset($fields['widgets'][(string)$n]);
            if (!$isWidget && !in_array($n, $fields['parents'], true)) return false;
            foreach ($d as $k => $v) if (!in_array($k, $allowed, true)) return false;
            if ($o['stream'] !== null) return false;
            if ($isWidget) {
                if (pdf6aName($d['Subtype'] ?? null) !== 'Widget') return false;
                $rect = $d['Rect'] ?? null;
                if (!$rect || $rect[0] !== 'array' || count($rect[1]) !== 4) return false;
                $want = $fields['widgets'][(string)$n];
                $got = array_map(function ($v) { return (float)$v[1]; }, $rect[1]);
                $got = [min($got[0], $got[2]), min($got[1], $got[3]), max($got[0], $got[2]), max($got[1], $got[3])];
                for ($c = 0; $c < 4; $c++) if (abs($got[$c] - $want[$c]) > 0.05) return false;
            } elseif (isset($d['Rect']) || isset($d['AP'])) {
                return false;
            }
            // Actions are the form's own (its date and number formatting),
            // carried over unchanged. A caller may not add, change or remove one.
            $wantAA = $fields['actions'][(string)$n] ?? null;
            $gotAA = isset($d['AA']) ? pdf6aCanon($d['AA']) : null;
            if ($gotAA !== $wantAA) return false;
            // Appearance and border details: plain values, no actions or icons.
            if (isset($d['MK'])) {
                if ($d['MK'][0] !== 'dict') return false;
                foreach ($d['MK'][1] as $k => $v) if (!in_array($k, ['R', 'BC', 'BG', 'CA', 'RC', 'AC'], true) || pdf6aRefs($v)) return false;
            }
            if (isset($d['BS'])) {
                if ($d['BS'][0] !== 'dict') return false;
                foreach ($d['BS'][1] as $k => $v) if (!in_array($k, ['Type', 'W', 'S', 'D'], true) || pdf6aRefs($v)) return false;
            }
            // A new object may be reached only as an appearance.
            foreach ($d as $k => $v) {
                foreach (pdf6aRefs($v) as $r) {
                    if ($r < $size) continue;
                    if ($k !== 'AP' || !isset($appearance[$r])) return false;
                }
            }
        }
        // A mark not placed on its page is not a signature.
        if ($inkNum !== null && $inkNum !== -1) return false;
        $signed = $inkNum === -1;
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * One ink annotation as pdf.js writes a drawn signature: plain keys, black
 * strokes inside the signature box, its look a new appearance stream.
 */
function pdf6aSignatureOk(array $d, array $sig, array $appearance): bool {
    foreach ($d as $k => $v) {
        if (!in_array($k, ['Type', 'Subtype', 'CreationDate', 'M', 'Rect', 'InkList', 'F', 'Rotate', 'BS', 'C', 'CA', 'AP'], true)) return false;
    }
    if (pdf6aName($d['Type'] ?? null) !== 'Annot') return false;
    $num = function ($v) { return $v && $v[0] === 'num' ? (float)$v[1] : null; };
    if ($num($d['F'] ?? null) !== 4.0) return false;                 // print, nothing else
    if (isset($d['Rotate']) && $num($d['Rotate']) !== 0.0) return false;
    if (isset($d['CA']) && $num($d['CA']) !== 1.0) return false;
    foreach (['CreationDate', 'M'] as $k) if (isset($d[$k]) && $d[$k][0] !== 'str') return false;
    [$x0, $y0, $x1, $y1] = $sig['rect'];
    $in = function ($x, $y) use ($x0, $y0, $x1, $y1) {
        return $x !== null && $y !== null && $x >= $x0 - 0.05 && $x <= $x1 + 0.05 && $y >= $y0 - 0.05 && $y <= $y1 + 0.05;
    };
    $rect = $d['Rect'] ?? null;
    if (!$rect || $rect[0] !== 'array' || count($rect[1]) !== 4) return false;
    $r = array_map($num, $rect[1]);
    if (!$in($r[0], $r[1]) || !$in($r[2], $r[3])) return false;
    // Strokes: lists of points, all inside the box, a sensible number of them.
    $ink = $d['InkList'] ?? null;
    if (!$ink || $ink[0] !== 'array' || !$ink[1] || count($ink[1]) > 200) return false;
    $total = 0;
    foreach ($ink[1] as $stroke) {
        if ($stroke[0] !== 'array' || !$stroke[1] || count($stroke[1]) % 2) return false;
        $total += count($stroke[1]);
        for ($i = 0; $i < count($stroke[1]); $i += 2) {
            if (!$in($num($stroke[1][$i]), $num($stroke[1][$i + 1]))) return false;
        }
    }
    if ($total > 8000) return false;
    // Black, a pen's width.
    if (isset($d['C'])) {
        if ($d['C'][0] !== 'array' || count($d['C'][1]) !== 3) return false;
        foreach ($d['C'][1] as $v) if ($num($v) !== 0.0) return false;
    }
    if (isset($d['BS'])) {
        if ($d['BS'][0] !== 'dict') return false;
        foreach ($d['BS'][1] as $k => $v) {
            $w = $num($v);
            if ($k !== 'W' || $w === null || $w < 0.2 || $w > 6) return false;
        }
    }
    // Its look: one new appearance stream, and no other reference anywhere.
    $ap = $d['AP'] ?? null;
    if (!$ap || $ap[0] !== 'dict' || array_keys($ap[1]) !== ['N']) return false;
    $n = $ap[1]['N'];
    if ($n[0] !== 'ref' || !isset($appearance[$n[1]])) return false;
    $refs = pdf6aRefs(['dict', $d]);
    return $refs === [$n[1]];
}
