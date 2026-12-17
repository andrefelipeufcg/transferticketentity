<?php

declare(strict_types=1);

$tag = $argv[1] ?? '';
$repository = $argv[2] ?? '';
$root = $argv[3] ?? '';
if (!preg_match('/\Av[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z]+(?:[.-][0-9A-Za-z]+)*)?\z/', $tag)
    || !preg_match('/\A[A-Za-z0-9_-]+\/[A-Za-z0-9_.-]+\z/', $repository)
    || !is_dir($root)
) {
    throw new RuntimeException('Expected a release tag vX.Y.Z or vX.Y.Z-suffix, its GitHub repository and a package directory.');
}

$setupPath = $root . '/setup.php';
require $setupPath;
$version = substr($tag, 1);
$setup = file_get_contents($setupPath);
if ($setup === false) {
    throw new RuntimeException('Unable to read setup.php.');
}
$setup = preg_replace(
    "/^define\('PLUGIN_TRANSFERTICKETENTITY_VERSION', '[^'\r\n]+'\);(?=\r?$)/m",
    "define('PLUGIN_TRANSFERTICKETENTITY_VERSION', '$version');",
    $setup,
    -1,
    $count
);
if ($setup === null || $count !== 1) {
    throw new RuntimeException('Expected exactly one plugin version declaration in setup.php.');
}

$manifestPath = $root . '/transferticketentity.xml';
$manifest = new DOMDocument();
$manifest->preserveWhiteSpace = false;
$manifest->formatOutput = true;
if (!$manifest->load($manifestPath, LIBXML_NONET)) {
    throw new RuntimeException('Unable to load transferticketentity.xml.');
}
$xpath = new DOMXPath($manifest);
$key = 'transferticketentity';
$versions = $xpath->query('/root/versions');
if ($xpath->evaluate('string(/root/key)') !== $key || $versions->length !== 1) {
    throw new RuntimeException('Invalid plugin key or versions section in transferticketentity.xml.');
}
$versions = $versions->item(0);
$compatibility = '>=' . PLUGIN_TRANSFERTICKETENTITY_MIN_GLPI . ' <=' . PLUGIN_TRANSFERTICKETENTITY_MAX_GLPI;
$download = "https://github.com/$repository/releases/download/$tag/glpi-$key-$tag.zip";
foreach ($xpath->query("version[num='$version']", $versions) as $previous) {
    $versions->removeChild($previous);
}
$entry = $manifest->createElement('version');
foreach (['num' => $version, 'compatibility' => $compatibility, 'download_url' => $download] as $name => $value) {
    $field = $manifest->createElement($name);
    $field->appendChild($manifest->createTextNode($value));
    $entry->appendChild($field);
}
$versions->insertBefore($entry, $versions->firstChild);
$changelogPath = $root . '/CHANGELOG.md';
$changelog = file_get_contents($changelogPath);
if ($changelog === false) {
    throw new RuntimeException('Unable to read CHANGELOG.md.');
}
// Rodar de novo na mesma versão (job de build sobre o commit já atualizado) não altera nada.
if (!str_contains($changelog, "\n## [$version] - ")) {
    if (!preg_match('/^## \[Unreleased\][ \t]*\r?\n(.*?)(?=^## \[|\z)/ms', $changelog, $match)) {
        throw new RuntimeException('Expected a "## [Unreleased]" section in CHANGELOG.md.');
    }
    // Notas escritas à mão têm prioridade; sem elas, usa os commits desde a tag anterior.
    $generated = trim($match[1]) === '' ? releaseNotesFromCommits() : '';
    if (trim($match[1]) === '' && $generated === '') {
        throw new RuntimeException('No notes under "## [Unreleased]" in CHANGELOG.md and no commits since the previous tag.');
    }
    // Deixa uma seção Unreleased vazia no topo para as notas do próximo release.
    $heading = "## [Unreleased]\n\n## [$version] - " . gmdate('Y-m-d') . ($generated === '' ? '' : "\n\n$generated");
    $changelog = preg_replace('/^## \[Unreleased\][ \t]*(?=\r?$)/m', $heading, $changelog, 1);
}

if (file_put_contents($setupPath, $setup) === false
    || $manifest->save($manifestPath) === false
    || file_put_contents($changelogPath, $changelog) === false
) {
    throw new RuntimeException('Unable to write release metadata.');
}

function releaseNotesFromCommits(): string
{
    exec('git describe --tags --abbrev=0 --match "v[0-9]*" HEAD~1', $previous, $code);
    $range = $code === 0 ? escapeshellarg($previous[0] . '..HEAD') : 'HEAD';
    exec("git log --reverse --format=%s $range", $subjects, $code);
    if ($code !== 0) {
        throw new RuntimeException('Unable to read the commit history.');
    }
    $lines = [];
    foreach ($subjects as $subject) {
        if (preg_match('/\A(feat|fix)(?:\([^)]*\))?!?: (.+)\z/', $subject, $match)) {
            $lines[$match[1]][] = '- ' . ucfirst($match[2]);
        } elseif (trim($subject) !== '') {
            $lines['other'][] = '- ' . $subject;
        }
    }
    $sections = [];
    foreach (['feat' => '### Added', 'fix' => '### Fixed', 'other' => '### Changed'] as $type => $title) {
        if (isset($lines[$type])) {
            $sections[] = $title . "\n" . implode("\n", $lines[$type]);
        }
    }
    return implode("\n\n", $sections);
}
