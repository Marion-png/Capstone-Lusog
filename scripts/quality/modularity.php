<?php

// Usage: php scripts/quality/modularity.php app   (ISO/IEC 25023 MMo-1-G, MMo-2-S; read-only)
// MMo-2-S: share of methods with cyclomatic complexity <= 10.
// MMo-1-G: share of classes that sit in no dependency cycle with another class.
$root = rtrim($argv[1], '/\\');
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$classes = [];   // fqcn => ['file'=>, 'refs'=>[short or fq names], 'ns'=>, 'uses'=>[alias=>fq]]
$methods = [];   // [class::method, cc, file]

$decisions = [T_IF, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_CASE, T_CATCH, T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_COALESCE];
$noTernaryBefore = ['(', ',', ':', '|', '&'];
$noTernaryTok = [T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_VAR, T_CONST, T_READONLY, T_FN, T_FUNCTION];

foreach ($files as $f) {
    if ($f->getExtension() !== 'php') {
        continue;
    }
    $src = file_get_contents($f->getPathname());
    $toks = array_values(array_filter(token_get_all($src), fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $ns = '';
    $uses = [];
    $cls = null;
    $depth = 0;
    $clsDepth = null;
    $fn = null;
    $fnDepth = null;
    $cc = 0;
    $pendingFn = null;
    $n = count($toks);
    for ($i = 0; $i < $n; $i++) {
        $t = $toks[$i];
        $id = is_array($t) ? $t[0] : $t;
        $text = is_array($t) ? $t[1] : $t;
        if ($id === T_NAMESPACE && $cls === null) {
            $ns = is_array($toks[$i + 1]) ? $toks[$i + 1][1] : '';

            continue;
        }
        if ($id === T_USE && $cls === null && $depth === 0) {
            $name = is_array($toks[$i + 1]) ? $toks[$i + 1][1] : '';
            $alias = substr($name, strrpos('\\'.$name, '\\'));
            if (is_array($toks[$i + 2]) && $toks[$i + 2][0] === T_AS) {
                $alias = $toks[$i + 3][1];
            }
            $uses[$alias] = ltrim($name, '\\');

            continue;
        }
        if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true) && $cls === null
            && is_array($toks[$i + 1]) && $toks[$i + 1][0] === T_STRING
            && ! (is_array($toks[$i - 1] ?? null) && $toks[$i - 1][0] === T_DOUBLE_COLON)) {
            $cls = ($ns ? $ns.'\\' : '').$toks[$i + 1][1];
            $classes[$cls] = ['file' => $f->getPathname(), 'refs' => [], 'ns' => $ns, 'uses' => $uses];
            $clsDepth = $depth;

            continue;
        }
        if ($cls !== null && in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $classes[$cls]['refs'][] = $text;
        }
        if ($cls !== null && $fn === null && $id === T_FUNCTION && is_array($toks[$i + 1]) && $toks[$i + 1][0] === T_STRING) {
            $pendingFn = $toks[$i + 1][1];
        }
        if ($id === ';' && $pendingFn !== null && $fn === null) {
            $pendingFn = null;
        } // abstract / interface
        if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            if ($pendingFn !== null && $fn === null && $id === '{') {
                $fn = $pendingFn;
                $fnDepth = $depth;
                $cc = 1;
                $pendingFn = null;
            }
            $depth++;

            continue;
        }
        if ($id === '}') {
            $depth--;
            if ($fn !== null && $depth === $fnDepth) {
                $methods[] = [$cls.'::'.$fn, $cc, $f->getPathname()];
                $fn = null;
            }
            if ($cls !== null && $depth === $clsDepth) {
                $cls = null;
            }

            continue;
        }
        if ($fn !== null) {
            if (in_array($id, $decisions, true)) {
                $cc++;
            }
            if ($id === '?') {
                $p = $toks[$i - 1];
                $pid = is_array($p) ? $p[0] : $p;
                if (! in_array($pid, $noTernaryBefore, true) && ! in_array($pid, $noTernaryTok, true)) {
                    $cc++;
                }
            }
        }
    }
}

// Resolve references to project classes.
$graph = [];
foreach ($classes as $c => $info) {
    $deps = [];
    foreach ($info['refs'] as $r) {
        $cands = [];
        if ($r[0] === '\\') {
            $cands[] = ltrim($r, '\\');
        } else {
            $first = explode('\\', $r)[0];
            if (isset($info['uses'][$first])) {
                $cands[] = $info['uses'][$first].substr($r, strlen($first));
            }
            $cands[] = ($info['ns'] ? $info['ns'].'\\' : '').$r;
        }
        foreach ($cands as $q) {
            if ($q !== $c && isset($classes[$q])) {
                $deps[$q] = true;
                break;
            }
        }
    }
    $graph[$c] = array_keys($deps);
}

// Tarjan SCC: a class in a component of size > 1 is in a dependency cycle.
$index = 0;
$stack = [];
$on = [];
$idx = [];
$low = [];
$inCycle = [];
$strong = function ($v) use (&$strong, &$index, &$stack, &$on, &$idx, &$low, &$graph, &$inCycle) {
    $idx[$v] = $low[$v] = $index++;
    $stack[] = $v;
    $on[$v] = true;
    foreach ($graph[$v] as $w) {
        if (! isset($idx[$w])) {
            $strong($w);
            $low[$v] = min($low[$v], $low[$w]);
        } elseif (! empty($on[$w])) {
            $low[$v] = min($low[$v], $idx[$w]);
        }
    }
    if ($low[$v] === $idx[$v]) {
        $comp = [];
        do {
            $w = array_pop($stack);
            $on[$w] = false;
            $comp[] = $w;
        } while ($w !== $v);
        if (count($comp) > 1) {
            foreach ($comp as $w) {
                $inCycle[$w] = true;
            }
        }
    }
};
foreach (array_keys($graph) as $v) {
    if (! isset($idx[$v])) {
        $strong($v);
    }
}

$ce = array_map('count', $graph);
$ca = array_fill_keys(array_keys($graph), 0);
foreach ($graph as $deps) {
    foreach ($deps as $d) {
        $ca[$d]++;
    }
}

$over = array_values(array_filter($methods, fn ($m) => $m[1] > 10));
usort($over, fn ($a, $b) => $b[1] <=> $a[1]);
$ccs = array_column($methods, 1);
sort($ccs);

$out = [
    'classes' => count($classes),
    'classes_in_no_cycle' => count($classes) - count($inCycle),
    'classes_in_cycles' => count($inCycle),
    'mean_efferent_coupling' => round(array_sum($ce) / max(1, count($ce)), 2),
    'max_efferent_coupling' => max($ce),
    'classes_ce_over_20' => count(array_filter($ce, fn ($x) => $x > 20)),
    'methods' => count($methods),
    'methods_cc_over_10' => count($over),
    'mean_cc' => round(array_sum($ccs) / max(1, count($ccs)), 2),
    'median_cc' => $ccs[intdiv(count($ccs), 2)],
    'max_cc' => end($ccs),
    'top_complex' => array_map(fn ($m) => str_replace('App\\', '', $m[0]).' = '.$m[1], array_slice($over, 0, 15)),
    'cycle_members' => array_map(fn ($c) => str_replace('App\\', '', $c), array_keys($inCycle)),
    'top_ce' => (function () use ($ce) {
        arsort($ce);

        return array_map(fn ($k, $v) => str_replace('App\\', '', $k).' = '.$v, array_keys(array_slice($ce, 0, 8, true)), array_slice($ce, 0, 8, true));
    })(),
];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
