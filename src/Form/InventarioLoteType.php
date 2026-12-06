<?php

// src/Form/InventarioLoteType.php
namespace App\Form;

use App\Entity\Articulo;
use App\Entity\InventarioLote;
use App\Repository\ArticuloRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;

class InventarioLoteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('articulo', EntityType::class, [
                'class' => Articulo::class,
                'query_builder' => fn (ArticuloRepository $er) => $er->getActivesforSelect(),
                'choice_label' => 'nombre',
                'label' => 'Artículo / Insumo',
                'label_attr' => ['class' => 'form-label fw-semibold'],
                'attr' => [
                    'class' => 'form-select srchSelect w-100',
                    'data-width' => '100%',
                ],
            ])
            ->add('lote', TextType::class, [
                'label' => 'Código de Lote',
                'label_attr' => ['class' => 'form-label fw-semibold'],
                'attr' => ['placeholder' => 'Ej: L-2026-X1', 'class' => 'form-control text-uppercase font-monospace'],
            ])
            ->add('fechaCaducidad', DateType::class, [
                'widget' => 'single_text',
                'label' => 'Fecha de Caducidad',
                'label_attr' => ['class' => 'form-label fw-semibold'],
                'attr' => ['class' => 'form-control'],
                'constraints' => [
                    new GreaterThanOrEqual('today', message: 'No puede ingresar insumos ya caducados.'),
                ],
            ])
            ->add('cantidadActual', NumberType::class, [
                'label' => 'Cantidad a Ingresar',
                'label_attr' => ['class' => 'form-label fw-semibold'],
                'attr' => [
                    'class' => 'form-control number-only',
                    'min' => 1,
                ],
                'required' => true,
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar la cantidad inicial del lote.'),
                ],
            ])
            ->add('precioCompra', NumberType::class, [
                'label' => 'Costo de Compra (Unitario)',
                'label_attr' => ['class' => 'form-label fw-semibold'],
                'attr' => [
                    'class' => 'form-control',
                    'data-controller' => 'mask',
                    'data-mask-type-value' => 'decimal',
                    'data-margin-calculator-target' => 'compra',
                    'data-action' => 'input->margin-calculator#calculate',
                ],
            ])
            ->add('precioVenta', NumberType::class, [
                'label' => 'Precio de Venta (Paciente)',
                'label_attr' => ['class' => 'form-label fw-semibold'],
                'attr' => [
                    'class' => 'form-control',
                    'data-controller' => 'mask',
                    'data-mask-type-value' => 'decimal',
                    'step' => '0.01',
                    'data-margin-calculator-target' => 'venta',
                    'data-action' => 'input->margin-calculator#calculate',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => InventarioLote::class,
        ]);
    }
}
