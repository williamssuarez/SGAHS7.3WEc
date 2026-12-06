<?php

namespace App\Repository;

use App\Entity\Quirofano;
use App\Entity\StatusRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Quirofano>
 */
class QuirofanoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Quirofano::class);
    }

    public function getActivesforSelect(): QueryBuilder
    {
        return $this->createQueryBuilder('q')
            ->distinct()
            ->select('q')
            ->where('q.status = :sts')
            ->orderBy('q.nombre', 'ASC')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive());
    }

    /**
     * @return Quirofano[]
     */
    public function getActivesforTable(): array
    {
        return $this->getActivesforSelect()->getQuery()->getResult();
    }
}
