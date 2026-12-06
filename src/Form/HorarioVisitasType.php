<?php

// src/Form/HorarioVisitasType.php
namespace App\Form;

use App\Entity\Area;
use App\Entity\HorarioVisitas;
use App\Repository\AreaRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class HorarioVisitasType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('area', EntityType::class, [
                'class' => Area::class,
                'choice_label' => 'nombre',
                'label' => 'Área / Servicio',
                'placeholder' => 'Seleccione un área...',
                'required' => true,
                'query_builder' => fn (AreaRepository $er) => $er->getActivesforSelect(),
                'attr' => [
                    'class' => 'form-select srchSelect w-100',
                    'data-width' => '100%',
                ],
            ])
            ->add('diaSemana', ChoiceType::class, [
                'label' => 'Día de la Semana',
                'choices' => array_flip(HorarioVisitas::DIAS_SEMANA),
                'required' => true,
                'attr' => [
                    'class' => 'form-select noSrchSelect w-100',
                    'data-width' => '100%',
                ],
            ])
            ->add('horaInicio', TimeType::class, [
                'label' => 'Hora de Inicio',
                'widget' => 'single_text',
                'required' => true,
                'attr' => ['class' => 'form-control'],
            ])
            ->add('horaFin', TimeType::class, [
                'label' => 'Hora de Finalización',
                'widget' => 'single_text',
                'required' => true,
                'attr' => ['class' => 'form-control'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => HorarioVisitas::class,
        ]);
    }
}
