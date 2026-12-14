<?php

/*
 * Dans une page Volt, l'en-tête (<x-slot name="header">) est rendu par le layout,
 * hors du composant Livewire : un wire:click y serait sans effet.
 */
it('ne met aucune action Livewire dans l’en-tête des pages', function () {
    $files = glob(__DIR__.'/../../resources/views/livewire/pages/{,*/}*.blade.php', GLOB_BRACE);
    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        preg_match_all('/<x-slot name="header">(.*?)<\/x-slot>/s', file_get_contents($file), $headers);
        foreach ($headers[1] as $header) {
            expect(preg_match('/wire:(?!navigate)[a-z]/', $header))->toBe(0, basename($file));
        }
    }
});
