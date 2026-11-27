<?php

namespace App\Repository;

use App\Entity\Emergencia;
use App\Entity\StatusRecord;
use App\Enum\EmergenciasEstados;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Emergencia>
 */
class EmergenciaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Emergencia::class);
    }

    public function getEmergencyByPatient4Check($patientId)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')

            ->where('u.status = :sts')
            ->andWhere('u.paciente = :paciente')
            ->andWhere('u.estado NOT IN (:states)')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('paciente', $patientId)
            ->setParameter('states', [EmergenciasEstados::DISCHARGED, EmergenciasEstados::DERIVED_CONSULTATION])
        ;

        return $query->getQuery()->getOneOrNullResult();
    }

    public function getActivesforTableByDateOnly(\DateTime $from, \DateTime $to)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')

            ->where('u.status = :sts')
            ->andWhere('u.fechaIngreso between :from AND :to')
            ->andWhere('u.estado = :estado')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('estado', EmergenciasEstados::DISCHARGED)
        ;

        return $query->getQuery()->getResult();
    }

    public function getActivesforTableByState($state, \DateTime $from, \DateTime $to)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u,a')

            ->innerJoin('u.altaMedica', 'a')

            ->where('u.status = :sts')
            ->andWhere('u.estado = :estado')
            ->andWhere('a.condicionAlta = :state')
            ->andWhere('u.fechaIngreso between :from AND :to')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('estado', EmergenciasEstados::DISCHARGED)
            ->setParameter('state', $state)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
        ;

        return $query->getQuery()->getResult();
    }

    public function createDataTablesDateOnlyQueryBuilder(\Doctrine\ORM\QueryBuilder $qb, \DateTime $from, \DateTime $to)
    {
        $qb->select('u')
           ->from(\App\Entity\Emergencia::class, 'u')
           ->where('u.status = :sts')
           ->andWhere('u.fechaIngreso between :from AND :to')
           ->andWhere('u.estado IN (:estados)')
           ->setParameter('sts', $this->getEntityManager()->getRepository(\App\Entity\StatusRecord::class)->getActive())
           ->setParameter('from', $from)
           ->setParameter('to', $to)
           ->setParameter('estados', [EmergenciasEstados::DISCHARGED, EmergenciasEstados::DERIVED_CONSULTATION]);
    }

    public function createDataTablesStateQueryBuilder(\Doctrine\ORM\QueryBuilder $qb, $state, \DateTime $from, \DateTime $to)
    {
        $qb->select('u')
           ->from(\App\Entity\Emergencia::class, 'u')
           ->where('u.status = :sts')
           ->andWhere('u.fechaIngreso between :from AND :to')
           ->setParameter('sts', $this->getEntityManager()->getRepository(\App\Entity\StatusRecord::class)->getActive())
           ->setParameter('from', $from)
           ->setParameter('to', $to);

        if ($state === EmergenciasEstados::DERIVED_CONSULTATION->value) {
            $qb->andWhere('u.estado = :estado')
               ->setParameter('estado', EmergenciasEstados::DERIVED_CONSULTATION);
            return;
        }

        $qb->innerJoin('u.altaMedica', 'a')
           ->andWhere('u.estado = :estado')
           ->andWhere('a.condicionAlta = :state')
           ->setParameter('estado', EmergenciasEstados::DISCHARGED)
           ->setParameter('state', $state);
    }
}
