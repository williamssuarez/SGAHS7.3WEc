<?php

namespace App\Repository;

use App\Entity\Consulta;
use App\Entity\InternalProfile;
use App\Entity\StatusRecord;
use App\Enum\ConsultaEstados;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Consulta>
 */
class ConsultaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Consulta::class);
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

    public function findPendingAppointmentsForDoctor(InternalProfile $doctorProfile, $state)
    {
        $qb = $this->createQueryBuilder('u');
        $this->applyActiveDoctorScope($qb, $doctorProfile, 'u');

        return $qb
            ->andWhere('u.estadoConsulta = :state')
            ->setParameter('state', $state)
            ->getQuery()
            ->getResult();
    }

    /**
     * Obtiene la cola viva por estado para un médico con relaciones precargadas (sin N+1).
     *
     * @return Consulta[]
     */
    public function findQueueByStateForDoctor(
        InternalProfile $doctorProfile,
        ConsultaEstados $state,
        string $orderDir = 'ASC'
    ): array {
        $qb = $this->createQueryBuilder('u')
            ->select('u', 'pac', 'esp', 'c', 'con', 'sol')
            ->leftJoin('u.paciente', 'pac')
            ->leftJoin('u.especialidad', 'esp')
            ->leftJoin('u.cita', 'c')
            ->leftJoin('c.consultorio', 'con')
            ->leftJoin('c.solicitud', 'sol');

        $this->applyActiveDoctorScope($qb, $doctorProfile, 'u');

        return $qb
            ->andWhere('u.estadoConsulta = :state')
            ->setParameter('state', $state)
            ->orderBy('u.fechaInicio', strtoupper($orderDir) === 'DESC' ? 'DESC' : 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Retorna conteos globales activos por estado y finalizadas del día para los KPIs y pastillas.
     *
     * @return array{active: int, pending: int, finished: int, canceled: int, total: int, finishedToday: int}
     */
    public function getSummaryCountsForDoctor(
        InternalProfile $doctorProfile,
        \DateTimeInterface $todayStart,
        \DateTimeInterface $todayEnd
    ): array {
        $counts = [
            'active' => 0,
            'pending' => 0,
            'finished' => 0,
            'canceled' => 0,
            'total' => 0,
            'finishedToday' => 0,
        ];

        $qb = $this->createQueryBuilder('u')
            ->select('u.estadoConsulta AS estado', 'COUNT(u.id) AS total');
        $this->applyActiveDoctorScope($qb, $doctorProfile, 'u');

        $rows = $qb
            ->groupBy('u.estadoConsulta')
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $row) {
            $key = $row['estado'] instanceof \BackedEnum ? (string) $row['estado']->value : (string) $row['estado'];
            if (array_key_exists($key, $counts)) {
                $val = (int) $row['total'];
                $counts[$key] = $val;
                $counts['total'] += $val;
            }
        }

        $qbToday = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)');
        $this->applyActiveDoctorScope($qbToday, $doctorProfile, 'u');

        $counts['finishedToday'] = (int) $qbToday
            ->andWhere('u.estadoConsulta = :finishedState')
            ->andWhere('((u.fechaFin IS NOT NULL AND u.fechaFin BETWEEN :todayStart AND :todayEnd) OR (u.fechaFin IS NULL AND u.fechaInicio BETWEEN :todayStart AND :todayEnd))')
            ->setParameter('finishedState', ConsultaEstados::FINISHED)
            ->setParameter('todayStart', $todayStart)
            ->setParameter('todayEnd', $todayEnd)
            ->getQuery()
            ->getSingleScalarResult();

        return $counts;
    }

    public function createDataTablesDoctorQueryBuilder(
        QueryBuilder $qb,
        ?InternalProfile $doctorProfile,
        string $state,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null
    ): void {
        $qb->select('u')->from(Consulta::class, 'u');

        if (!$doctorProfile) {
            $qb->where('1 = 0');
            return;
        }

        $this->applyActiveDoctorScope($qb, $doctorProfile, 'u');

        if ($state !== 'all') {
            $enumState = ConsultaEstados::tryFrom($state);
            if ($enumState === null) {
                $qb->andWhere('1 = 0');
                return;
            }
            $qb->andWhere('u.estadoConsulta = :state')
               ->setParameter('state', $enumState);
        }

        if ($from !== null && $to !== null) {
            $qb->andWhere('u.fechaInicio BETWEEN :from AND :to')
               ->setParameter('from', $from)
               ->setParameter('to', $to);
        }
    }

    /**
     * Aplica filtro de registro activo y alcance del médico (asignado o en sus especialidades).
     * Evita cláusulas IN () inválidas en PostgreSQL cuando el médico no posee especialidades.
     */
    private function applyActiveDoctorScope(QueryBuilder $qb, InternalProfile $doctorProfile, string $alias = 'u'): void
    {
        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();

        $qb->andWhere("{$alias}.status = :sts")
           ->setParameter('sts', $activeStatus);

        $specialties = $doctorProfile->getEspecialidades();
        if ($specialties->count() > 0) {
            $qb->andWhere("({$alias}.doctor = :doctor OR ({$alias}.doctor IS NULL AND {$alias}.especialidad IN (:specialties)))")
               ->setParameter('doctor', $doctorProfile)
               ->setParameter('specialties', $specialties);
        } else {
            $qb->andWhere("{$alias}.doctor = :doctor")
               ->setParameter('doctor', $doctorProfile);
        }
    }
}
