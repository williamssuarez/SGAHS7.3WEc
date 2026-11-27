<?php

namespace App\Form;

use App\Entity\Especialidades;
use App\Entity\InternalProfile;
use App\Entity\StatusRecord;
use App\Entity\TurnoDoctor;
use App\Repository\EspecialidadesRepository;
use App\Repository\InternalProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

class TurnoDoctorType extends AbstractType
{
    public function __construct(
        private EntityManagerInterface $em,
        private CacheManager $imagineCacheManager,
        #[Autowire('%app.paciente_photo_path%')]
        private string $pacientePhotoPath,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('especialidad', EntityType::class, [
                'class' => Especialidades::class,
                'label' => 'Especialidad',
                'label_attr' => [
                    'class' => 'form-label'
                ],
                'attr' => [
                    'data-cascading-doctor-target' => 'especialidad',
                    'class' => 'srchSelect'
                ],
                //'data' => $especialidad,
                'required' => true,
                'query_builder' => function (EspecialidadesRepository $er) {
                    return $er->getActivesforSelect();
                }
            ])
            ->add('dayOfWeek', ChoiceType::class, [
                'label' => 'Día de la Semana',
                'label_attr' => [
                    'class' => 'form-label'
                ],
                'choices' => [
                    'Lunes' => 1,
                    'Martes' => 2,
                    'Miércoles' => 3,
                    'Jueves' => 4,
                    'Viernes' => 5,
                    'Sábado' => 6,
                    'Domingo' => 7,
                ],
                'required' => true,
                'attr' => [
                    'class' => 'noSrchSelect'
                ],
            ])
            ->add('startTime', TimeType::class, [
                'widget' => 'single_text',
                'label' => 'Hora de Inicio',
                'label_attr' => [
                    'class' => 'form-label mask'
                ],
                'attr' => [
                    'class' => 'mask form-control',
                    'data-inputmask' => " 'alias': 'datetime', 'clearIncomplete': true, 'inputFormat': 'hh:ii' ",
                ],
                'required' => true,
            ])
            ->add('endTime', TimeType::class, [
                'widget' => 'single_text',
                'label' => 'Hora de Cierre',
                'label_attr' => [
                    'class' => 'form-label mask'
                ],
                'attr' => [
                    'class' => 'mask form-control',
                    'data-inputmask' => " 'alias': 'datetime', 'clearIncomplete': true, 'inputFormat': 'hh:ii' ",
                ],
                'required' => true,
            ])
            ->add('consultorio', EntityType::class, [
                'class' => \App\Entity\Consultorios::class,
                'label' => 'Consultorio',
                'label_attr' => [
                    'class' => 'form-label'
                ],
                'choice_label' => 'nombre',
                'attr' => [
                    'class' => 'srchSelect'
                ],
                'required' => true,
                'query_builder' => function (\App\Repository\ConsultoriosRepository $er) {
                    return $er->getActivesforSelect();
                }
            ])
        ;

        // 2. The Modifier (ONLY recreates the dynamic doctor field)
        $formModifier = function (FormInterface $form, ?Especialidades $especialidad = null) {
            $form->add('doctor', EntityType::class, [
                'class' => InternalProfile::class,
                'label' => 'Doctor',
                'label_attr' => [
                    'class' => 'form-label'
                ],
                'choice_label' => fn (InternalProfile $p) => $p->getNombre() . ' ' . $p->getApellido(),
                'choice_value' => 'id',
                'choice_attr' => function (InternalProfile $p): array {
                    $initials = mb_strtoupper(
                        mb_substr(trim((string) $p->getNombre()), 0, 1)
                        . mb_substr(trim((string) $p->getApellido()), 0, 1)
                    ) ?: 'DR';

                    $avatarUrl = '';
                    $webUser = $p->getWebUser();
                    if ($webUser && $webUser->getAvatarUrl()) {
                        $raw = $webUser->getAvatarUrl();
                        $avatarUrl = str_starts_with($raw, 'http')
                            ? $raw
                            : $this->imagineCacheManager->getBrowserPath(
                                $this->pacientePhotoPath . $raw,
                                'patient_profile',
                                [],
                                null,
                                UrlGeneratorInterface::ABSOLUTE_PATH
                            );
                    }

                    return [
                        'data-name' => trim((string) $p->getNombreCompleto()),
                        'data-doc' => $p->getDocumentoFormateado(),
                        'data-specs' => implode(', ', $p->getNombresEspecialidadesActivas()),
                        'data-initials' => $initials,
                        'data-avatar' => $avatarUrl,
                    ];
                },
                'placeholder' => $especialidad ? 'Seleccione un Doctor' : 'Seleccione una Especialidad primero',
                'attr' => [
                    'disabled' => $especialidad === null,
                    'data-cascading-doctor-target' => 'doctor',
                    'class' => 'form-select apple-doctor-select'
                ],
                'query_builder' => fn (InternalProfileRepository $er) => $er->getDoctorsByEspecialidadQueryBuilder($especialidad)
            ]);
        };

        // 3. Lifecycle Events
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($formModifier) {
            $turno = $event->getData();
            $especialidad = $turno ? $turno->getEspecialidad() : null;

            $formModifier($event->getForm(), $especialidad);
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($formModifier) {
            $data = $event->getData();
            if (!$data) return;

            $especialidadId = $data['especialidad'] ?? null;
            $especialidad = $especialidadId ? $this->em->getRepository(Especialidades::class)->find($especialidadId) : null;

            $formModifier($event->getForm(), $especialidad);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => TurnoDoctor::class,
        ]);
    }
}
