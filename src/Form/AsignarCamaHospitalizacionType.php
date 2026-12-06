<?php

namespace App\Form;

use App\Entity\HospitalizacionCama;
use App\Entity\Hospitalizaciones;
use App\Entity\StatusRecord;
use App\Enum\CamaEstados;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

class AsignarCamaHospitalizacionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('camaActual', EntityType::class, [
                'class' => HospitalizacionCama::class,
                'label' => 'Seleccione una Cama Disponible',
                'placeholder' => '--- Elija una cama ---',
                'required' => true,
                'query_builder' => function (EntityRepository $er) {
                    $activeStatus = $er->getEntityManager()->getRepository(StatusRecord::class)->getActive();

                    return $er->createQueryBuilder('c')
                        ->join('c.habitacion', 'z')
                        ->join('z.area', 'a')
                        ->where('c.estado = :estado')
                        ->andWhere('c.status = :sts')
                        ->andWhere('z.status = :sts')
                        ->andWhere('a.status = :sts')
                        ->setParameter('estado', CamaEstados::AVAILABLE)
                        ->setParameter('sts', $activeStatus)
                        ->orderBy('a.nombre', 'ASC')
                        ->addOrderBy('z.nombre', 'ASC')
                        ->addOrderBy('c.codigo', 'ASC');
                },
                'group_by' => function(HospitalizacionCama $cama) {
                    return $cama->getHabitacion()->getArea()->getNombre();
                },
                'choice_label' => function(HospitalizacionCama $cama) {
                    return 'Habitación: ' . $cama->getHabitacion()->getNombre() . ' - Cama: ' . $cama->getCodigo();
                },
                'attr' => ['class' => 'form-select'],
                'constraints' => [
                    new NotNull(message: 'Debe seleccionar una cama disponible.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Hospitalizaciones::class,
        ]);
    }
}
