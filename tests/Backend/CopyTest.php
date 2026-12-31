<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\Backend;

use Contao\Widget;
use PHPUnit\Framework\TestCase;

/**
 * On copying a record (also "save and duplicate" and copying a channel) Contao sets a
 * "doNotCopy" field to the default of the DCA, or else empties it.
 */
class CopyTest extends TestCase
{
    public function testACopyStartsWithTheDefaultsOfTheDatabase(): void
    {
        $previous = $GLOBALS['TL_DCA'] ?? null;
        $GLOBALS['TL_DCA']['tl_newsletter'] = ['palettes' => ['default' => '{title_legend},subject'], 'fields' => ['sent' => [], 'date' => []]];

        require __DIR__.'/../../contao/dca/tl_newsletter.php';

        $checked = [];

        foreach ($GLOBALS['TL_DCA']['tl_newsletter']['fields'] as $name => $field) {
            if (!($field['eval']['doNotCopy'] ?? false)) {
                continue;
            }

            $copied = \array_key_exists('default', $field) ? $field['default'] : Widget::getEmptyValueByFieldType($field['sql']);
            $this->assertEquals($field['sql']['default'], $copied, $name);
            $checked[] = $name;
        }

        $this->assertContains('sendState', $checked);
        $GLOBALS['TL_DCA'] = $previous;
    }
}
