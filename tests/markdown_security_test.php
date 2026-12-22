<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/markdown.php';

/**
 * Analyse le HTML comme un navigateur et cherche un attribut on* ou une adresse
 * dont le protocole n'est pas http(s).
 */
function markdown_test_html_is_safe(string $html): bool
{
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"><body>' . $html . '</body>');

    foreach ($document->getElementsByTagName('*') as $element) {
        if (in_array($element->tagName, ['script', 'iframe', 'svg', 'style'], true)) {
            return false;
        }

        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);

            if (str_starts_with($name, 'on')) {
                return false;
            }

            if (in_array($name, ['href', 'src'], true)
                && preg_match('#^\s*(?!https?:)[a-z][a-z0-9+.-]*:#i', $attribute->value) === 1
            ) {
                return false;
            }
        }
    }

    return true;
}

$tests = [];
$payloads = [
    'lien imbriqué dans une image' => '![[x](https://a.invalid/i.png) y](https:// onerror=alert z)',
    'image imbriquée dans un lien' => '[![x](https://a.invalid/i.png)](https:// onerror=alert z)',
    'crochets multiples' => '![[[x](https://a.invalid) [y](https:// onerror=alert z)](https:// onclick=alert z)',
    'image fichier et lien' => '[[x.png](file.php?id=1) y](https:// onerror=alert z)',
    'balise script' => '<script>alert(1)</script>',
    'lien javascript' => '[a](javascript:alert)',
    'image javascript' => '![a](javascript:alert)',
    'guillemet dans une adresse' => '[a](https://x" onclick=alert z)',
    'guillemet dans un texte d’image' => '![x" onerror=alert z](https://a.invalid)',
    'formule dans un texte d’image' => '![$" onerror=alert z$](https://a.invalid)',
    'formule dans une adresse' => '[a](https://x/$" onclick=alert z$)',
    'mise en forme dans une image' => '![**x** `y`](https://a.invalid/*z*)',
];

foreach ($payloads as $name => $payload) {
    $tests['Charge neutralisée : ' . $name] = markdown_test_html_is_safe(render_markdown($payload));
    $tests['Charge neutralisée en tableau : ' . $name] = markdown_test_html_is_safe(
        render_markdown("| A | B |\n| --- | --- |\n| " . $payload . ' | b |')
    );
}

$tests['Lien simple'] = trim(render_markdown('[Site](https://exemple.fr)'))
    === '<p><a href="https://exemple.fr" target="_blank" rel="noopener noreferrer">Site</a></p>';
$tests['Lien mis en forme'] = str_contains(render_markdown('[**Site**](https://exemple.fr)'), '><strong>Site</strong></a>');
$tests['Lien avec paramètres'] = str_contains(render_markdown('[a](https://exemple.fr/?a=1&b=2)'), 'href="https://exemple.fr/?a=1&amp;b=2"');
$tests['Image simple'] = trim(render_markdown('![Photo](https://exemple.fr/i.png)'))
    === '<p><img class="markdown-image" src="https://exemple.fr/i.png" alt="Photo" loading="lazy"></p>';
$tests['Fichier image affiché'] = str_contains(render_markdown('[photo.png](file.php?id=3)'), '<img ');
$tests['Fichier non image lié'] = str_contains(render_markdown('[cours.pdf](file.php?id=3)'), '<a ');
$tests['Plusieurs liens et images'] = substr_count(
    render_markdown('![a](https://a.fr) et [b](https://b.fr) puis [c](https://c.fr)'),
    'https://'
) === 3;

// Preuve que le contrôle détecte bien une injection.
$tests['Détecteur opérationnel'] = markdown_test_html_is_safe('<img src="https://x" onerror=alert>') === false;

$failures = 0;
foreach ($tests as $name => $passed) {
    if (!$passed) {
        $failures++;
        fwrite(STDERR, $name . " : échec\n");
    }
}

if ($failures > 0) {
    exit(1);
}

echo count($tests) . " tests de sécurité Markdown réussis.\n";
