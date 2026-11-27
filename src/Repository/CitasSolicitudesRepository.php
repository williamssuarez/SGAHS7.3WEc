<?php

namespace App\Repository;

use App\Entity\CitasSolicitudes;
use App\Entity\StatusRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CitasSolicitudes>
 */
class CitasSolicitudesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CitasSolicitudes::class);
    }

    public function getActivesforTable()
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')

            ->where('u.status = :sts')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
        ;

        return $query->getQuery()->getResult();
    }

    public function getActivesforTableByPaciente($pacienteId)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')

            ->where('u.status = :sts')
            ->andWhere('u.paciente = :paciente')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('paciente', $pacienteId)
        ;

        return $query->getQuery()->getResult();
    }

    public function getActivesforTableByState($state)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')

            ->where('u.status = :sts')
            ->andWhere('u.estadoConsulta = :state')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('state', $state)
        ;

        return $query->getQuery()->getResult();
    }

    /**
     * Counts appointment requests grouped by specialty for a given date range.
     */
    public function countRequestsBySpecialty(\DateTimeInterface $startDate, \DateTimeInterface $endDate): array
    {
        return $this->createQueryBuilder('s')
            ->select('e.nombre AS specialtyName', 'COUNT(s.id) AS totalRequests')
            ->join('s.especialidad', 'e')
            ->where('s.status = :sts')
            ->andWhere('s.created between :start AND :end')
            ->andWhere('s.estadoSolicitud NOT IN (:excluded)')
            ->andWhere('e.status = :sts')
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->setParameter('excluded', [
                \App\Enum\CitasSolicitudesEstados::CANCELED,
                \App\Enum\CitasSolicitudesEstados::REJECTED
            ])
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->groupBy('e.id')
            ->getQuery()
            ->getArrayResult();
    }
}
