<?php

namespace eZ\Publish\Core\FieldType\XmlText;

use eZ\Publish\API\Repository\FieldTypeService;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

class FormType extends AbstractType
{
    /**
     * @var \eZ\Publish\API\Repository\FieldTypeService
     */
    private $fieldTypeService;

    public function __construct(FieldTypeService $fieldTypeService)
    {
        $this->fieldTypeService = $fieldTypeService;
    }

    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder
            ->add('xml', TextareaType::class, ['attr' => ['rows' => 10]])
            ->addModelTransformer(
                new FormValueTransformer(
                    $this->fieldTypeService->getFieldType('ezxmltext')
                )
            );
    }

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'invalid_message' => 'The text of the field "{{ field }}" is no valid XML. The stored text was kept.'
                . ' Correct the text, or create a new draft from an earlier version in which the text is readable.',
            'invalid_message_parameters' => static function (Options $options) {
                return ['{{ field }}' => is_string($options['label']) ? $options['label'] : ''];
            },
        ]);
    }

    public function getBlockPrefix()
    {
        return 'ezplatform_fieldtype_ezxmltext';
    }
}
