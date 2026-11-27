<?php

namespace App\Form;

use App\Entity\CitasConfiguraciones;
use App\Entity\Especialidades;
use App\Repository\EspecialidadesRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

class CitasConfiguracionesType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('especialidad', EntityType::class, [
                'class' => Especialidades::class,
                'label' => 'Especialidad',
                'placeholder' => 'Seleccione una especialidad...',
                'label_attr' => [
                    'class' => 'apple-input-label',
                ],
                'attr' => [
                    'class' => 'form-select srchSelect',
                    'data-placeholder' => 'Seleccione una especialidad...',
                ],
                'required' => true,
                'query_builder' => function (EspecialidadesRepository $er) {
                    return $er->getActivesforSelect();
                },
            ])
            ->add('maxPacientesDia', NumberType::class, [
                'label' => 'Pacientes máximos por día',
                'label_attr' => [
                    'class' => 'apple-input-label',
                ],
                'attr' => [
                    'class' => 'form-control number-only',
                    'maxLength' => 4,
                    'inputmode' => 'numeric',
                    'pattern' => '[0-9]*',
                    'placeholder' => 'Ej: 12',
                ],
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar el máximo de pacientes a atender por día.'),
                ],
            ])
            ->add('descripcion', TextareaType::class, [
                'label' => 'Descripción o nota operativa (Opcional)',
                'label_attr' => [
                    'class' => 'apple-input-label',
                ],
                'required' => false,
                'attr' => [
                    'class' => 'form-control',
                    'placeholder' => 'Ej: Esquema estándar de consultas matutinas y vespertinas',
                    'rows' => 2,
                ],
            ])
            ->add('tieneEdadPrioridad', CheckboxType::class, [
                'label' => 'Priorizar pacientes por edad mínima',
                'label_attr' => [
                    'class' => 'form-check-label small fw-medium',
                ],
                'attr' => [
                    'class' => 'form-check-input',
                    'role' => 'switch',
                    'data-conditional-field-target' => 'trigger',
                    'data-action' => 'change->conditional-field#toggle',
                ],
                'required' => false,
            ])
            ->add('edadPrioridad', NumberType::class, [
                'label' => 'Edad mínima para prioridad (años)',
                'label_attr' => [
                    'class' => 'apple-input-label',
                ],
                'attr' => [
                    'class' => 'form-control number-only',
                    'maxLength' => 3,
                    'inputmode' => 'numeric',
                    'pattern' => '[0-9]*',
                    'placeholder' => 'Ej: 60',
                ],
                'required' => false,
            ])
            ->add('duracionCita', NumberType::class, [
                'label' => 'Duración promedio por cita (min)',
                'label_attr' => [
                    'class' => 'apple-input-label',
                ],
                'attr' => [
                    'class' => 'form-control number-only',
                    'maxLength' => 4,
                    'inputmode' => 'numeric',
                    'pattern' => '[0-9]*',
                    'placeholder' => 'Ej: 20, 30...',
                ],
                'required' => true,
                'constraints' => [
                    new NotBlank(message: 'Debe ingresar la duración promedio por cita.'),
                ],
            ])
            ->add('tieneTiempoReceso', CheckboxType::class, [
                'label' => 'Incluir receso entre citas',
                'label_attr' => [
                    'class' => 'form-check-label small fw-medium',
                ],
                'attr' => [
                    'class' => 'form-check-input',
                    'role' => 'switch',
                    'data-conditional-field-target' => 'trigger',
                    'data-action' => 'change->conditional-field#toggle change->config-validator#calculate',
                ],
                'required' => false,
            ])
            ->add('tiempoReceso', NumberType::class, [
                'label' => 'Minutos de receso entre citas',
                'label_attr' => [
                    'class' => 'apple-input-label',
                ],
                'attr' => [
                    'class' => 'form-control number-only',
                    'placeholder' => 'Ej: 5, 10...',
                    'maxLength' => 2,
                    'inputmode' => 'numeric',
                    'pattern' => '[0-9]*',
                ],
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CitasConfiguraciones::class,
        ]);
    }
}
