<?php

namespace App\Repository;

use App\Entity\InventarioLote;
use App\Entity\StatusRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<InventarioLote>
 */
class InventarioLoteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InventarioLote::class);
    }

    /**
     * @return InventarioLote[]
     */
    public function getActivesWithArticulo(): array
    {
        return $this->createQueryBuilder('l')
            ->select('l', 'a')
            ->innerJoin('l.articulo', 'a')
            ->where('l.status = :sts')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->orderBy('l.fechaCaducidad', 'ASC')
            ->addOrderBy('a.nombre', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
