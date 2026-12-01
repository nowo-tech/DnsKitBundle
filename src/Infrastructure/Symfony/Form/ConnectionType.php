<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Form;

use Nowo\DnsKitBundle\Infrastructure\Symfony\Ui\DnsKitPages;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The connection form of the optional UI (contract sections 12.1 and 16): the label (add, relabel), the API token
 * (add, replace; a password field that is always empty, never pre-filled, never echoed after an error, no
 * autocomplete: a third-party API secret, not the person's own sign-in credential; text correction off, Chrome Modern
 * Web Guidance "forms"), the version read with the page (relabel, replace) and the *Test connection* button (checks the
 * token without storing it). CSRF on (REQ-SEC-005). Values are validated by the kit's value objects, not here.
 *
 * @extends AbstractType<mixed>
 */
final class ConnectionType extends AbstractType
{
    /**
     * {@inheritDoc}
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['with_label'] === true) {
            $builder->add('label', TextType::class, ['label' => 'ui.connection.label', 'required' => true, 'attr' => ['maxlength' => 80, 'autocomplete' => 'off', 'data-testid' => 'dns-connection-label']]);
        }
        if ($options['with_token'] === true) {
            $builder->add('token', PasswordType::class, [
                'label'        => 'ui.connection.token',
                'help'         => 'ui.connection.token_help',
                'required'     => true,
                'always_empty' => true,
                'attr'         => ['autocomplete' => 'off', 'autocorrect' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'maxlength' => 512, 'data-testid' => 'dns-connection-token'],
            ]);
            $builder->add('test', SubmitType::class, ['label' => 'ui.connection.test', 'attr' => ['class' => 'nowo-ui-btn nowo-ui-btn--secondary', 'formnovalidate' => 'formnovalidate', 'data-testid' => 'dns-connection-test']]);
        }
        if ($options['with_version'] === true) {
            $builder->add('version', HiddenType::class);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'with_label'         => true,
            'with_token'         => true,
            'with_version'       => false,
            'translation_domain' => DnsKitPages::DOMAIN,
            'csrf_token_id'      => 'nowo_dns_kit_connection',
        ]);
        $resolver->setAllowedTypes('with_label', 'bool');
        $resolver->setAllowedTypes('with_token', 'bool');
        $resolver->setAllowedTypes('with_version', 'bool');
    }
}
