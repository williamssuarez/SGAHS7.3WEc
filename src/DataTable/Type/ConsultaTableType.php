<?php

namespace App\DataTable\Type;

use App\Entity\Consulta;
use App\Repository\ConsultaRepository;
use Doctrine\ORM\QueryBuilder;
use Omines\DataTablesBundle\Adapter\Doctrine\ORMAdapter;
use Omines\DataTablesBundle\Column\TwigColumn;
use Omines\DataTablesBundle\DataTable;
use Omines\DataTablesBundle\DataTableTypeInterface;

class ConsultaTableType implements DataTableTypeInterface
{
    public function __construct(
        private readonly ConsultaRepository $consultaRepository
    ) {
    }

    public function configure(DataTable $dataTable, array $options): void
    {
        // En PostgreSQL LIKE es sensible a mayúsculas; TwigColumn requiere '%' . $value . '%' en rightExpr custom
        $lowerLike = static fn (string $value): string => '%' . mb_strtolower(trim($value)) . '%';

        $dataTable
            ->add('paciente', TwigColumn::class, [
                'label' => 'Paciente',
                'template' => 'consulta/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'pac.nombre',
                'leftExpr' => "LOWER(CONCAT(COALESCE(pac.nombre, ''), ' ', COALESCE(pac.apellido, ''), ' ', COALESCE(pac.cedula, '')))",
                'rightExpr' => $lowerLike,
                'searchable' => true,
                'globalSearchable' => true,
            ])
            ->add('especialidad', TwigColumn::class, [
                'label' => 'Especialidad',
                'template' => 'consulta/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'esp.nombre',
                'leftExpr' => "LOWER(COALESCE(esp.nombre, ''))",
                'rightExpr' => $lowerLike,
                'searchable' => true,
                'globalSearchable' => true,
            ])
            ->add('tipo', TwigColumn::class, [
                'label' => 'Tipo',
                'template' => 'consulta/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.tipoConsulta',
                'searchable' => false,
            ])
            ->add('fechaInicio', TwigColumn::class, [
                'label' => 'Fecha',
                'template' => 'consulta/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.fechaInicio',
                'searchable' => false,
            ])
            ->add('estado', TwigColumn::class, [
                'label' => 'Estado',
                'template' => 'consulta/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.estadoConsulta',
                'searchable' => false,
            ])
            ->add('observacion', TwigColumn::class, [
                'label' => 'Observación',
                'template' => 'consulta/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.observacion',
                'leftExpr' => "LOWER(COALESCE(u.observacion, ''))",
                'rightExpr' => $lowerLike,
                'searchable' => true,
                'globalSearchable' => true,
            ])
            ->add('acciones', TwigColumn::class, [
                'label' => 'Acciones',
                'template' => 'consulta/_columns.html.twig',
                'className' => 'align-middle text-end',
                'searchable' => false,
                'orderable' => false,
            ])
            ->addOrderBy('fechaInicio', DataTable::SORT_DESCENDING)
            ->createAdapter(ORMAdapter::class, [
                'entity' => Consulta::class,
                'query' => function (QueryBuilder $builder) use ($options) {
                    $this->consultaRepository->createDataTablesDoctorQueryBuilder(
                        $builder,
                        $options['doctorProfile'] ?? null,
                        (string) ($options['state'] ?? 'finished'),
                        $options['startDate'] ?? null,
                        $options['endDate'] ?? null
                    );

                    $builder
                        ->leftJoin('u.paciente', 'pac')
                        ->leftJoin('u.especialidad', 'esp');
                },
            ]);
    }
}
