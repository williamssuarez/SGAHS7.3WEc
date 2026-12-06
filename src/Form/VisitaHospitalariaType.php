<?php

namespace App\Form;

use App\Entity\VisitaHospitalaria;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

class VisitaHospitalariaType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('identificacionVisitante', TextType::class, [
                'label' => 'Cédula / Documento de Identidad',
                'attr' => [
                    'class' => 'form-control number-only apple-tabular-nums',
                    'inputmode' => 'numeric',
                    'placeholder' => 'Ej: 12345678',
                ],
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar la identificación del visitante.'),
                ],
            ])
            ->add('nombreVisitante', TextType::class, [
                'label' => 'Nombre Completo del Visitante',
                'attr' => [
                    'placeholder' => 'Nombres y Apellidos',
                    'class' => 'form-control',
                ],
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar el nombre del visitante.'),
                ],
            ])
            ->add('parentesco', ChoiceType::class, [
                'label' => 'Parentesco / Relación',
                'choices' => [
                    'Madre / Padre' => 'Madre/Padre',
                    'Esposo(a) / Pareja' => 'Pareja',
                    'Hijo(a)' => 'Hijo/a',
                    'Hermano(a)' => 'Hermano/a',
                    'Familiar Directo' => 'Familiar',
                    'Amigo(a)' => 'Amigo/a',
                    'Representante Legal' => 'Representante',
                ],
                'attr' => [
                    'class' => 'form-select srchSelect w-100',
                    'data-width' => '100%',
                ],
                'constraints' => [
                    new NotBlank(message: 'Debe seleccionar el parentesco.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => VisitaHospitalaria::class,
        ]);
    }
}
