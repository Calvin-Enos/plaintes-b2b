<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class UiSourceConstraintsTest extends TestCase
{
    public function test_depot_source_keeps_the_four_steps_in_order(): void
    {
        $source = $this->read('resources/js/Pages/Portal/Depot.jsx');
        $tokens = $this->read('resources/js/design-tokens.js');

        $titles = ['Votre demande', 'Les faits', 'Identité', 'Vérification'];
        $offset = 0;
        foreach ($titles as $title) {
            $position = strpos($tokens, $title, $offset);
            $this->assertNotFalse($position, 'Étape manquante dans les tokens : '.$title);
            $offset = $position + strlen($title);
        }

        $this->assertStringContainsString('formOrderV1', $source);
        $this->assertStringContainsString('Que voulez-vous signaler ?', $source);
        $this->assertStringContainsString('Note vocale', $source);
        $this->assertStringContainsString('Rester anonyme', $source);
        $this->assertStringContainsString('Vérifiez avant d\'envoyer.', $source);

        $fieldOrder = [
            'Que voulez-vous signaler ?',
            'Entreprise',
            'Lieu',
            'Précisez le lieu',
            "Date de l'événement",
            'Note vocale',
            "Que s'est-il passé ?",
            'Où ?',
            'Quel impact ?',
            'Photo ou PDF',
            'Rester anonyme',
            'Donner mon nom',
            'Vérifiez avant d\'envoyer.',
        ];

        $cursor = 0;
        foreach ($fieldOrder as $label) {
            $position = strpos($source, $label, $cursor);
            $this->assertNotFalse($position, 'Libellé absent ou hors ordre : '.$label);
            $cursor = $position + strlen($label);
        }
    }

    public function test_v1_screens_have_no_external_link_or_recourse(): void
    {
        $files = [
            'resources/js/Pages/Portal/Depot.jsx',
            'resources/js/Pages/Portal/Confirmation.jsx',
            'resources/js/Pages/Portal/Suivi.jsx',
            'resources/js/Pages/Backoffice/Sav.jsx',
            'resources/js/Pages/Ethics/Espace.jsx',
            'resources/js/Components/PortalShell.jsx',
            'resources/js/Components/BackofficeShell.jsx',
        ];

        foreach ($files as $file) {
            $source = $this->read($file);
            $this->assertDoesNotMatchRegularExpression('/https?:\/\//i', $source, $file.' contient une URL externe');
            $this->assertDoesNotMatchRegularExpression('/target\s*=\s*[\'"]_blank[\'"]/i', $source, $file.' ouvre un onglet externe');
            $this->assertDoesNotMatchRegularExpression('/m[ée]diateur|tribunal|autorit[ée] de r[ée]gulation|recours externe/i', $source, $file);
        }
    }

    public function test_suivi_keeps_contestation_visible_and_pin_gated(): void
    {
        $source = $this->read('resources/js/Pages/Portal/Suivi.jsx');

        $this->assertStringContainsString('Confirmer la résolution', $source);
        $this->assertStringContainsString('Contester la réponse', $source);
        $this->assertStringContainsString('contestationEnabled ?', $source);
        $this->assertStringContainsString('trackingPinRequired ?', $source);
        $this->assertStringContainsString('trackingPinRequired = false', $source);
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 2).'/'.$relative;
        $contents = file_get_contents($path);
        $this->assertNotFalse($contents, 'Fichier illisible : '.$relative);

        return $contents;
    }
}
