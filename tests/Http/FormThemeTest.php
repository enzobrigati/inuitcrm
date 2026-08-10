<?php

declare(strict_types=1);

/*
 * This file is part of the inuitcrm project.
 *
 * (c) Enzo Brigati <pro.enzobrg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Http;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Twig\Environment;

/**
 * Le thème de formulaire est la seule configuration Twig du projet dont une erreur reste
 * silencieuse jusqu'au premier rendu réel. Ce test l'exerce sur les types qui couvrent
 * ses trois mécaniques : surcharge de classes, chaîne `parent()` à travers deux `use`,
 * et blocs absents de `tailwind_2_layout`.
 */
final class FormThemeTest extends KernelTestCase
{
    private function render(): string
    {
        self::bootKernel();
        $container = self::getContainer();

        $factory = $container->get(FormFactoryInterface::class);
        self::assertInstanceOf(FormFactoryInterface::class, $factory);

        $twig = $container->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        $form = $factory->createBuilder()
            ->add('nom', TextType::class)
            // Ni textarea ni date ne sont redéfinis par tailwind_2_layout : leur rendu
            // dépend de l'import explicite de form_div_layout.
            ->add('description', TextareaType::class)
            ->add('jour', DateType::class)
            ->add('actif', CheckboxType::class)
            ->add('valider', SubmitType::class)
            ->getForm();

        return $twig->createTemplate('{{ form(form) }}')->render(['form' => $form->createView()]);
    }

    public function testAppliesSemanticTokensInsteadOfRawTailwindColors(): void
    {
        $html = $this->render();

        self::assertStringContainsString('text-fg', $html);
        self::assertStringContainsString('bg-surface', $html);
        // Couleurs brutes héritées de tailwind_2_layout : elles doivent avoir disparu.
        self::assertStringNotContainsString('text-gray-800', $html);
        self::assertStringNotContainsString('border-gray-300', $html);
    }

    public function testRendersBlocksAbsentFromTailwindLayout(): void
    {
        $html = $this->render();

        // textarea_widget n'existe pas dans tailwind_2_layout : sans l'import explicite de
        // form_div_layout, `parent()` y serait introuvable et le rendu lèverait.
        self::assertStringContainsString('<textarea', $html);
        self::assertStringContainsString('rows="4"', $html);
    }

    public function testHiddenFieldsCarryNoClass(): void
    {
        $html = $this->render();

        self::assertMatchesRegularExpression('/<input type="hidden"[^>]*>/', $html);
        self::assertDoesNotMatchRegularExpression('/<input type="hidden"[^>]*class=/', $html);
    }

    public function testSubmitButtonUsesPrimaryTokens(): void
    {
        $html = $this->render();

        self::assertStringContainsString('bg-primary', $html);
        self::assertStringContainsString('text-primary-contrast', $html);
    }

    public function testCheckboxRowKeepsAccessibilityAttributes(): void
    {
        $html = $this->render();

        self::assertStringContainsString('type="checkbox"', $html);
        self::assertStringContainsString('checked:bg-primary', $html);
    }
}
