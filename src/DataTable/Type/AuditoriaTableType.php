<?php

namespace App\DataTable\Type;

use App\Entity\Audit;
use App\Repository\AuditRepository;
use Doctrine\ORM\QueryBuilder;
use Omines\DataTablesBundle\Adapter\Doctrine\ORMAdapter;
use Omines\DataTablesBundle\Column\TwigColumn;
use Omines\DataTablesBundle\DataTable;
use Omines\DataTablesBundle\DataTableTypeInterface;

class AuditoriaTableType implements DataTableTypeInterface
{
    private AuditRepository $auditRepository;

    public function __construct(AuditRepository $auditRepository)
    {
        $this->auditRepository = $auditRepository;
    }

    public function configure(DataTable $dataTable, array $options): void
    {
        $dataTable
            ->add('id', TwigColumn::class, [
                'label' => '#',
                'template' => 'auditoria/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.id',
                'searchable' => false,
                'globalSearchable' => false,
            ])
            ->add('tipoAudit', TwigColumn::class, [
                'label' => 'Tipo',
                'template' => 'auditoria/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.tipoAudit',
                'searchable' => false,
            ])
            ->add('descripcion', TwigColumn::class, [
                'label' => 'Detalles',
                'template' => 'auditoria/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.descripcion',
                'searchable' => true,
                'globalSearchable' => true,
            ])
            ->add('direccionIp', TwigColumn::class, [
                'label' => 'Dirección IP',
                'template' => 'auditoria/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.direccionIp',
                'searchable' => true,
                'globalSearchable' => true,
            ])
            ->add('usuario', TwigColumn::class, [
                'label' => 'Usuario',
                'template' => 'auditoria/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.uidCreate',
                'searchable' => false,
            ])
            ->add('fecha', TwigColumn::class, [
                'label' => 'Fecha',
                'template' => 'auditoria/_columns.html.twig',
                'className' => 'align-middle',
                'field' => 'u.created',
                'searchable' => false,
            ])
            ->addOrderBy('id', DataTable::SORT_DESCENDING)
            ->createAdapter(ORMAdapter::class, [
                'entity' => Audit::class,
                'query' => function (QueryBuilder $builder) use ($options) {
                    $startDate = $options['startDate'] ?? null;
                    $endDate = $options['endDate'] ?? null;
                    $state = $options['state'] ?? 'all';
                    $userId = $options['userId'] ?? null;
                    $scope = $options['scope'] ?? 'all';

                    $this->auditRepository->createDataTablesQueryBuilder(
                        $builder,
                        $startDate,
                        $endDate,
                        $state,
                        $userId !== null ? (string) $userId : null,
                        (string) $scope
                    );
                },
            ]);
    }
}
