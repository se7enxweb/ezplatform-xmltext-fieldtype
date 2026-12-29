<?php

namespace eZ\Publish\Core\FieldType\XmlText;

use Ibexa\Contracts\Core\Repository\FieldTypeService;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;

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

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('xml', TextareaType::class, ['attr' => ['rows' => 10]])
            ->addModelTransformer(
                new FormValueTransformer(
                    $this->fieldTypeService->getFieldType('ezxmltext'),
                    is_string($options['label'] ?? null) ? $options['label'] : $builder->getName()
                )
            );
    }

    public function getBlockPrefix(): string
    {
        return 'ezplatform_fieldtype_ezxmltext';
    }
}
