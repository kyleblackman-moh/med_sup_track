<?php

// Speed stage 4 (Kyle, 2026-12-16): the menu and header stay in place from page to page.
// A page that uses AppLayout without withAppShell would show no menu at all.

it('keeps the menu in place on every page that uses AppLayout', function () {
    $pages = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/resources/js/pages', FilesystemIterator::SKIP_DOTS));
    $checked = 0;

    foreach ($pages as $file) {
        $code = (string) file_get_contents($file->getPathname());
        if (! str_contains($code, '<AppLayout')) {
            continue;
        }
        $checked++;
        expect(preg_match('/^export default function (\w+)/m', $code, $name))->toBe(1, $file->getFilename())
            ->and($code)->toContain("\n{$name[1]}.layout = withAppShell;\n");
    }

    expect($checked)->toBeGreaterThan(20);
});

it('names real page files to fetch ahead', function () {
    $root = dirname(__DIR__, 2).'/resources/js';
    preg_match_all("/'([a-z-]+(?:\/[a-z-]+)*)'/", explode("/**\n * Kyle", (string) file_get_contents("{$root}/lib/preload-pages.ts"))[0], $found);
    $names = array_filter($found[1], fn (string $n) => ! in_array($n, ['@/types'], true));

    expect(count($names))->toBeGreaterThan(15);
    foreach ($names as $name) {
        expect(file_exists("{$root}/pages/{$name}.tsx"))->toBeTrue($name);
    }
});
