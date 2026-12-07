<?php

namespace JoliCode\MediaBundle\Bridge\Form\Type;

use JoliCode\MediaBundle\Metadata\Model\MediaMetadata;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Gives a title to a media, from the uploader: the form is never rendered, its fields are posted by the script.
 */
class MetadataTitleType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('key', HiddenType::class, [
                'constraints' => [new NotBlank()],
            ])
            ->add('title', TextType::class, [
                'required' => false,
                'constraints' => [new Length(max: MediaMetadata::TITLE_MAX_LENGTH)],
            ])
        ;
    }
}
