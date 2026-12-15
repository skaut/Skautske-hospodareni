<?php

declare(strict_types=1);

namespace App;

use Nette;
use Nette\Forms\Controls\BaseControl;
use Nette\Forms\Controls\Button;
use Nette\Forms\Rendering\DefaultFormRenderer;
use Nette\Utils\Strings;

use function array_keys;
use function implode;
use function is_array;

// We cannot use typehints because of LSP
// phpcs:disable SlevomatCodingStandard.TypeHints.TypeHintDeclaration

/**
 * Inspired by https://github.com/aleswita/FormRenderer.
 */
class Bootstrap5FormRenderer extends DefaultFormRenderer
{
    /** @var array<string, array<string, Nette\Utils\Html|string|null>> */
    public array $wrappers = [
        'form' => ['container' => null],
        'error' => [
            'container' => 'div class="row mb-3"',
            'item' => 'div class="col-12 alert alert-danger"',
        ],
        'group' => [
            'container' => null,
            'label' => 'p class="h3 mt-4"',
            'description' => 'p class="ps-3 lead"',
        ],
        'controls' => ['container' => null],
        'pair' => [
            'container' => 'div class="mb-3"',
            '.required' => null,
            '.optional' => null,
            '.odd' => null,
            '.error' => null,
        ],
        'control' => [
            'container' => null,
            '.odd' => null,
            'description' => 'small class="text-muted"',
            'requiredsuffix' => null,
            'errorcontainer' => 'div class="invalid-feedback"',
            'erroritem' => null,
            '.required' => null,
            '.text' => null,
            '.password' => null,
            '.file' => null,
            '.email' => null,
            '.number' => null,
            '.submit' => null,
            '.image' => null,
            '.button' => null,
        ],
        'label' => [
            'container' => null,
            'suffix' => null,
            'requiredsuffix' => '*',
        ],
        'hidden' => ['container' => null],
    ];

    public function renderErrors(?Nette\Forms\Control $control = null, bool $own = true): string
    {
        if (
            $control instanceof Nette\Forms\Controls\Checkbox
            || $control instanceof Nette\Forms\Controls\RadioList
            || $control instanceof Nette\Forms\Controls\UploadControl
        ) {
            $originalErrorContainer = $this->wrappers['control']['errorcontainer'];

            $this->wrappers['control']['errorcontainer'] = 'div class="invalid-feedback d-block"';

            $errors = parent::renderErrors($control, $own);

            $this->wrappers['control']['errorcontainer'] = $originalErrorContainer;

            return $errors;
        }

        return parent::renderErrors($control, $own);
    }

    /** @param BaseControl[] $controls */
    public function renderPairMulti(array $controls): string
    {
        $hasPrimaryButton = false;

        foreach ($controls as $control) {
            if (! $control instanceof Button) {
                continue;
            }

            $prototype = $control->getControlPrototype();
            $class = $prototype->getAttribute('class') ?? [];

            if (is_array($class) && ! Strings::contains(implode(' ', array_keys($class)), 'btn btn-')) {
                $prototype->appendAttribute('class', $hasPrimaryButton ? 'btn btn-outline-secondary' : 'btn btn-primary');
            }

            $hasPrimaryButton = true;
        }

        return parent::renderPairMulti($controls);
    }

    public function renderLabel(Nette\Forms\Control $control): Nette\Utils\Html
    {
        if (! $control instanceof BaseControl) {
            return parent::renderLabel($control);
        }

        $labelPrototype = $control->getLabelPrototype();

        if ($control instanceof Nette\Forms\Controls\Checkbox || $control instanceof Nette\Forms\Controls\CheckboxList) {
            $labelPrototype->appendAttribute('class', 'form-check-label');
        } elseif ($control instanceof Nette\Forms\Controls\RadioList) {
            $labelPrototype->appendAttribute('class', 'form-check-label');
        } else {
            $labelPrototype->appendAttribute('class', 'form-label');
        }

        return parent::renderLabel($control);
    }

    public function renderControl(Nette\Forms\Control $control): Nette\Utils\Html
    {
        if (! $control instanceof BaseControl) {
            return parent::renderControl($control);
        }

        $controlPrototype = $control->getControlPrototype();

        if ($control instanceof Nette\Forms\Controls\Checkbox) {
            $controlPrototype->appendAttribute('class', 'form-check-input');
        } elseif ($control instanceof Nette\Forms\Controls\CheckboxList) {
            $controlPrototype->appendAttribute('class', 'form-check-input');
            $control->separatorPrototype->setName('div')->appendAttribute('class', 'form-check form-check-inline');
        } elseif ($control instanceof Nette\Forms\Controls\RadioList) {
            $control->containerPrototype->setName('div')->appendAttribute('class', 'form-check');
            $control->itemLabelPrototype->addClass('form-check-label');
            $controlPrototype->appendAttribute('class', 'form-check-input');
        } elseif ($control instanceof Nette\Forms\Controls\UploadControl) {
            $controlPrototype->appendAttribute('class', 'form-control-file');

            if ($control->hasErrors()) {
                $controlPrototype->appendAttribute('class', 'is-invalid');
            }
        } elseif ($control instanceof Nette\Forms\Controls\SelectBox) {
            $controlPrototype->appendAttribute('class', 'form-select');
        } else {
            if ($control->hasErrors()) {
                $control->controlPrototype->appendAttribute('class', 'is-invalid');
            }

            $control->controlPrototype->appendAttribute('class', 'form-control');
        }

        return parent::renderControl($control);
    }
}
