<?php

namespace App\Form;

use App\Entity\Articulo;
use App\Enum\ArticuloCategoria;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\PositiveOrZero;

class ArticuloType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nombre', TextType::class, [
                'label' => 'Nombre',
                'label_attr' => [
                    'class' => 'form-label fw-semibold',
                ],
                'attr' => [
                    'class' => 'form-control',
                    'placeholder' => 'Ej: Propofol 10mg/ml...',
                    'autocomplete' => 'off',
                ],
                'required' => true,
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar el nombre del artículo.'),
                ],
            ])
            ->add('codigoBarras', TextType::class, [
                'label' => 'Código de Barras',
                'label_attr' => [
                    'class' => 'form-label fw-semibold',
                ],
                'attr' => [
                    'class' => 'form-control font-monospace',
                    'placeholder' => 'Ej: HS-1000433232549678',
                    'autocomplete' => 'off',
                ],
                'required' => true,
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar el código de barras.'),
                ],
            ])
            ->add('categoria', EnumType::class, [
                'class' => ArticuloCategoria::class,
                'label' => 'Categoría',
                'label_attr' => [
                    'class' => 'form-label fw-semibold',
                ],
                'attr' => [
                    'class' => 'form-select noSrchSelect w-100',
                    'data-width' => '100%',
                ],
                'expanded' => false,
                'required' => true,
                'choice_label' => fn (ArticuloCategoria $choice) => $choice->getReadableText(),
            ])
            ->add('unidadMedida', TextType::class, [
                'label' => 'Unidad de Medida',
                'label_attr' => [
                    'class' => 'form-label fw-semibold',
                ],
                'attr' => [
                    'class' => 'form-control',
                    'placeholder' => 'Ej: 1 ampolla 20ml, 1 unidad...',
                ],
                'required' => true,
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar el tipo de unidad.'),
                ],
            ])
            ->add('stockMinimo', NumberType::class, [
                'label' => 'Stock Mínimo',
                'label_attr' => [
                    'class' => 'form-label fw-semibold',
                ],
                'attr' => [
                    'class' => 'form-control number-only',
                    'placeholder' => 'Ej: 10',
                    'min' => 0,
                ],
                'required' => true,
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar el stock mínimo.'),
                    new PositiveOrZero(message: 'El stock mínimo no puede ser negativo.'),
                ],
            ])
            ->add('descripcion', TextareaType::class, [
                'label' => 'Descripción (Opcional)',
                'label_attr' => [
                    'class' => 'form-label fw-semibold',
                ],
                'attr' => [
                    'class' => 'form-control',
                    'rows' => 3,
                    'placeholder' => 'Detalles de presentación, concentración o uso quirúrgico...',
                ],
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Articulo::class,
        ]);
    }
}
