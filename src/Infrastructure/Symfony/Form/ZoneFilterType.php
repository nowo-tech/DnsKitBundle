<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Form;

use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Ui\DnsKitPages;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The GET filters of the zone list (contract section 16): search, connection, status, "expiring in 30 days", "show
 * deleted". No CSRF (a read-only GET form); values are validated again by `ZoneFilter`.
 *
 * @extends AbstractType<mixed>
 */
final class ZoneFilterType extends AbstractType
{
    /**
     * {@inheritDoc}
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $statuses = [];
        foreach (ZoneStatus::cases() as $status) {
            $statuses['ui.zone_status.' . $status->value] = $status->value;
        }
        $builder
            ->add('q', SearchType::class, ['label' => 'ui.filter.search', 'required' => false, 'attr' => ['maxlength' => 100, 'autocorrect' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'data-testid' => 'dns-filter-search']])
            ->add('connection', ChoiceType::class, ['label' => 'ui.filter.connection', 'required' => false, 'choices' => $options['connections'], 'choice_translation_domain' => false, 'placeholder' => 'ui.filter.any'])
            ->add('status', ChoiceType::class, ['label' => 'ui.filter.status', 'required' => false, 'choices' => $statuses, 'placeholder' => 'ui.filter.any'])
            ->add('expiring', CheckboxType::class, ['label' => 'ui.filter.expiring', 'required' => false])
            ->add('deleted', CheckboxType::class, ['label' => 'ui.filter.deleted', 'required' => false]);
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
            'connections'        => [],
            'translation_domain' => DnsKitPages::DOMAIN,
        ]);
        $resolver->setAllowedTypes('connections', 'array');
    }

    /**
     * No name prefix: `?q=…&status=…`.
     */
    public function getBlockPrefix(): string
    {
        return '';
    }
}
