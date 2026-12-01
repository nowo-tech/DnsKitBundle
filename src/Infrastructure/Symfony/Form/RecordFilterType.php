<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Form;

use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Ui\DnsKitPages;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The GET filters of a zone's records (contract section 16): search in name or content, record type. No CSRF (a
 * read-only GET form); values are validated again by `RecordFilter`.
 *
 * @extends AbstractType<mixed>
 */
final class RecordFilterType extends AbstractType
{
    /**
     * {@inheritDoc}
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $types = [];
        foreach (RecordType::cases() as $type) {
            $types[$type->value] = $type->value;
        }
        $builder
            ->add('q', SearchType::class, ['label' => 'ui.filter.search', 'required' => false, 'attr' => ['maxlength' => 100, 'autocorrect' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'data-testid' => 'dns-record-search']])
            ->add('type', ChoiceType::class, ['label' => 'ui.filter.type', 'required' => false, 'choices' => $types, 'choice_translation_domain' => false, 'placeholder' => 'ui.filter.any']);
    }

    /**
     * {@inheritDoc}
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method'             => 'GET',
            'csrf_protection'    => false,
            'allow_extra_fields' => true,
            'translation_domain' => DnsKitPages::DOMAIN,
        ]);
    }

    /**
     * No name prefix: `?q=…&type=…`.
     */
    public function getBlockPrefix(): string
    {
        return '';
    }
}
