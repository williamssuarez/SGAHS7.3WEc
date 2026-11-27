<?php

namespace App\Tests\Controller;

use App\Controller\AttachmentController;
use App\Controller\ConsultaController;
use App\Entity\Attachments;
use App\Entity\Citas;
use App\Entity\Consulta;
use App\Entity\Especialidades;
use App\Entity\InternalProfile;
use App\Entity\Paciente;
use App\Entity\StatusRecord;
use App\Entity\User;
use App\Enum\AuditTipos;
use App\Enum\ConsultaEstados;
use App\Repository\StatusRecordRepository;
use App\Repository\UserRepository;
use App\Service\AttachmentUploader;
use App\Service\AuditService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ConsultaControllerTest extends KernelTestCase
{
    public function testEnfermedadesNewConsultaRouteHasLeadingSlash(): void
    {
        self::bootKernel();
        /** @var RouterInterface $router */
        $router = self::getContainer()->get(RouterInterface::class);

        $url = $router->generate('app_paciente_enfermedades_new_consulta', ['id' => 42], UrlGeneratorInterface::ABSOLUTE_PATH);
        $this->assertSame('/paciente/enfermedades/42/new-consulta', $url);
    }

    public function testAssertConsultaAccessEnforcesStatusAndDoctorScope(): void
    {
        $activeStatus = $this->createStatusRecord(1);
        $removedStatus = $this->createStatusRecord(2);
        $especialidadCardio = $this->createEspecialidad(10);
        $especialidadPedia = $this->createEspecialidad(20);

        $doctorA = $this->createDoctorProfile(100, [$especialidadCardio]);
        $doctorB = $this->createDoctorProfile(200, [$especialidadPedia]);
        $userA = $this->createUserWithProfile(100, $doctorA);

        $em = $this->createMockEntityManager($activeStatus, $removedStatus, $userA);

        $controller = $this->buildConsultaController($userA, isAdmin: false);
        $assertMethod = new \ReflectionMethod(ConsultaController::class, 'assertConsultaAccess');

        // 1. Registro eliminado lógicamente -> 404
        $deletedConsulta = (new Consulta())->setStatus($removedStatus)->setDoctor($doctorA);
        try {
            $assertMethod->invoke($controller, $deletedConsulta, $em);
            $this->fail('Se esperaba NotFoundHttpException para consulta inactiva.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }

        // 2. Consulta asignada a otro médico -> 403
        $otherDoctorConsulta = (new Consulta())->setStatus($activeStatus)->setDoctor($doctorB);
        try {
            $assertMethod->invoke($controller, $otherDoctorConsulta, $em);
            $this->fail('Se esperaba AccessDeniedException para consulta de otro médico.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        // 3. Consulta sin médico asignado pero de especialidad del médico A -> permitido
        $specialtyConsulta = (new Consulta())->setStatus($activeStatus)->setDoctor(null)->setEspecialidad($especialidadCardio);
        $resolvedProfile = $assertMethod->invoke($controller, $specialtyConsulta, $em);
        $this->assertSame($doctorA, $resolvedProfile);

        // 4. ROLE_ADMIN puede acceder incluso a consulta de otro médico
        $adminController = $this->buildConsultaController($userA, isAdmin: true);
        $this->assertSame($doctorA, $assertMethod->invoke($adminController, $otherDoctorConsulta, $em));
    }

    public function testIniciarAndFinalizarRejectInvalidStates(): void
    {
        $activeStatus = $this->createStatusRecord(1);
        $doctor = $this->createDoctorProfile(100);
        $user = $this->createUserWithProfile(100, $doctor);
        $em = $this->createMockEntityManager($activeStatus, $this->createStatusRecord(2), $user);
        $audit = $this->createStub(AuditService::class);

        $controller = $this->buildConsultaController($user, isAdmin: false);

        $finishedConsulta = $this->setEntityId((new Consulta())
            ->setStatus($activeStatus)
            ->setDoctor($doctor)
            ->setEstadoConsulta(ConsultaEstados::FINISHED), 55);

        $respIniciar = $controller->iniciar($finishedConsulta, $em, $audit);
        $this->assertSame('/consulta/55', $respIniciar->headers->get('Location'));
        $this->assertSame(ConsultaEstados::FINISHED, $finishedConsulta->getEstadoConsulta());

        $pendingConsulta = $this->setEntityId((new Consulta())
            ->setStatus($activeStatus)
            ->setDoctor($doctor)
            ->setEstadoConsulta(ConsultaEstados::PENDING), 56);

        $respFinalizar = $controller->finalizar($pendingConsulta, $em, $audit);
        $this->assertSame('/consulta/56', $respFinalizar->headers->get('Location'));
        $this->assertSame(ConsultaEstados::PENDING, $pendingConsulta->getEstadoConsulta());
    }

    public function testDeletePerformsSoftDeleteOnlyOnEligibleConsultas(): void
    {
        $activeStatus = $this->createStatusRecord(1);
        $removedStatus = $this->createStatusRecord(2);
        $doctor = $this->createDoctorProfile(100);
        $user = $this->createUserWithProfile(100, $doctor);

        $em = $this->createMockEntityManager($activeStatus, $removedStatus, $user);
        $em->expects($this->never())->method('remove');
        $em->expects($this->once())->method('flush');

        $controller = $this->buildConsultaController($user, isAdmin: true, csrfValid: true);

        // Bloqueada si tiene Cita vinculada
        $withCita = $this->setEntityId((new Consulta())
            ->setStatus($activeStatus)
            ->setEstadoConsulta(ConsultaEstados::PENDING)
            ->setCita(new Citas()), 71);
        $controller->delete(new Request([], ['_token' => 'ok']), $withCita, $em);
        $this->assertSame($activeStatus, $withCita->getStatus());

        // Elegible: PENDING sin Cita ni Vitales -> cambia a StatusRecord::getRemove()
        $eligible = $this->setEntityId((new Consulta())
            ->setStatus($activeStatus)
            ->setEstadoConsulta(ConsultaEstados::PENDING), 72);
        $controller->delete(new Request([], ['_token' => 'ok']), $eligible, $em);
        $this->assertSame($removedStatus, $eligible->getStatus());
    }

    public function testAttachmentDeleteRejectsInactiveOrMismatchedConsulta(): void
    {
        $activeStatus = $this->createStatusRecord(1);
        $removedStatus = $this->createStatusRecord(2);
        $paciente = $this->setEntityId(new Paciente(), 10);
        $paciente->setNombre('Ana');

        $attachment = $this->setEntityId((new Attachments())
            ->setPaciente($paciente)
            ->setFilename('lab.pdf')
            ->setFiletype('application/pdf')
            ->setFilehash('abc.pdf'), 90);

        $pendingConsulta = $this->setEntityId((new Consulta())
            ->setStatus($activeStatus)
            ->setPaciente($paciente)
            ->setEstadoConsulta(ConsultaEstados::PENDING), 99);

        $consultaRepo = $this->createStub(EntityRepository::class);
        $consultaRepo->method('find')->willReturn($pendingConsulta);

        $statusRepo = $this->createStub(StatusRecordRepository::class);
        $statusRepo->method('getActive')->willReturn($activeStatus);
        $statusRepo->method('getRemove')->willReturn($removedStatus);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnMap([
            [Consulta::class, $consultaRepo],
            [StatusRecord::class, $statusRepo],
        ]);
        $em->expects($this->never())->method('remove');

        $uploader = $this->createMock(AttachmentUploader::class);
        $uploader->expects($this->never())->method('delete');

        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('persistAudit');

        $controller = new AttachmentController();
        $controller->setContainer($this->buildContainer(new User(), isAdmin: true, isDoctor: true, csrfValid: true));

        $response = $controller->delete(
            new Request(['consulta_id' => 99], ['_token' => 'ok']),
            $attachment,
            $em,
            $uploader,
            $audit
        );

        $this->assertSame(409, $response->getStatusCode());
    }

    private function buildConsultaController(User $user, bool $isAdmin, bool $csrfValid = false): ConsultaController
    {
        $controller = new ConsultaController();
        $controller->setContainer($this->buildContainer($user, $isAdmin, isDoctor: true, csrfValid: $csrfValid));
        return $controller;
    }

    private function buildContainer(User $user, bool $isAdmin, bool $isDoctor, bool $csrfValid): Container
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $tokenStorage = $this->createStub(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => match ($attribute) {
                'ROLE_ADMIN' => $isAdmin,
                'ROLE_DOCTOR' => $isDoctor || $isAdmin,
                default => false,
            }
        );

        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $name, array $params = []): string => match ($name) {
                'app_consulta_show' => '/consulta/' . ($params['id'] ?? 0),
                'app_consulta_index' => '/consulta',
                default => '/',
            }
        );

        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn($csrfValid);

        $container = new Container();
        $container->set('security.token_storage', $tokenStorage);
        $container->set('security.authorization_checker', $authChecker);
        $container->set('request_stack', $requestStack);
        $container->set('router', $router);
        $container->set('security.csrf.token_manager', $csrf);

        return $container;
    }

    private function createMockEntityManager(StatusRecord $activeStatus, StatusRecord $removedStatus, User $user): EntityManagerInterface
    {
        $statusRepo = $this->createStub(StatusRecordRepository::class);
        $statusRepo->method('getActive')->willReturn($activeStatus);
        $statusRepo->method('getRemove')->willReturn($removedStatus);

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('find')->willReturn($user);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnMap([
            [StatusRecord::class, $statusRepo],
            [User::class, $userRepo],
        ]);

        return $em;
    }

    private function createStatusRecord(int $id): StatusRecord
    {
        return $this->setEntityId(new StatusRecord(), $id);
    }

    private function createEspecialidad(int $id): Especialidades
    {
        return $this->setEntityId(new Especialidades(), $id);
    }

    /**
     * @param Especialidades[] $especialidades
     */
    private function createDoctorProfile(int $id, array $especialidades = []): InternalProfile
    {
        $profile = $this->setEntityId(new InternalProfile(), $id);
        foreach ($especialidades as $esp) {
            $profile->addEspecialidade($esp);
        }
        return $profile;
    }

    private function createUserWithProfile(int $id, InternalProfile $profile): User
    {
        $user = $this->setEntityId(new User(), $id);
        $user->setInternalProfile($profile);
        return $user;
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function setEntityId(object $entity, int $id): object
    {
        $prop = new \ReflectionProperty($entity, 'id');
        $prop->setValue($entity, $id);
        return $entity;
    }
}
