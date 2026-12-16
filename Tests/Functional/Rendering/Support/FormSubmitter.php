<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering\Support;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * Builds the body a browser without JavaScript would post for a form in rendered HTML: its
 * successful controls (HTML §4.10.21.4) — hidden and text-like inputs, checked checkboxes and
 * radios, the selected option of each select, and the submit button that was pressed.
 *
 * Tests describe an interaction ("tick fr", "press the /P/ node", "choose title asc") and this
 * turns it into exactly the fields the markup would send, so a test fails when the markup would
 * fail a real visitor.
 */
final class FormSubmitter
{
    private HTMLDocument $document;

    public function __construct(string $html)
    {
        $this->document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    public function form(string $selector): Element
    {
        $form = $this->document->querySelector($selector);

        if (!$form instanceof Element || $form->tagName !== 'FORM') {
            throw new \RuntimeException(sprintf('No form matches "%s"', $selector), 1790238400);
        }

        return $form;
    }

    public function hasForm(string $selector): bool
    {
        return $this->document->querySelector($selector) instanceof Element;
    }

    /**
     * @param list<string> $toggle Checkbox/radio values whose checked state the visitor flips.
     * @param array<string, string> $fill Input or select name → value the visitor enters or picks.
     * @param string|null $press Value of the submit button pressed; null presses none by name.
     * @return list<array{0: string, 1: string}> Name/value pairs in document order.
     */
    public function body(Element $form, array $toggle = [], array $fill = [], ?string $press = null): array
    {
        $pairs = [];

        foreach ($form->querySelectorAll('input, select, button') as $control) {
            $name = (string)$control->getAttribute('name');
            $type = strtolower((string)($control->getAttribute('type') ?? ''));

            if ($control->tagName === 'SELECT') {
                if ($name === '') {
                    continue;
                }
                $value = $fill[$name] ?? null;
                if ($value === null) {
                    $selected = $control->querySelector('option[selected]') ?? $control->querySelector('option');
                    $value = $selected instanceof Element ? (string)$selected->getAttribute('value') : '';
                }
                $pairs[] = [$name, $value];
                continue;
            }

            if ($control->tagName === 'BUTTON' || $type === 'submit') {
                if ($press !== null && $name !== '' && $control->getAttribute('value') === $press) {
                    $pairs[] = [$name, (string)$control->getAttribute('value')];
                }
                continue;
            }

            if ($name === '') {
                continue;
            }

            if ($type === 'checkbox' || $type === 'radio') {
                $value = (string)$control->getAttribute('value');
                $checked = $control->hasAttribute('checked');
                if (in_array($value, $toggle, true)) {
                    $checked = !$checked;
                }
                if ($checked) {
                    $pairs[] = [$name, $value];
                }
                continue;
            }

            $pairs[] = [$name, $fill[$name] ?? (string)$control->getAttribute('value')];
        }

        return $pairs;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    public static function encode(array $pairs): string
    {
        return implode('&', array_map(
            static fn (array $pair): string => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]),
            $pairs,
        ));
    }
}
