<?php

namespace ControleOnline\Entity;

use Symfony\Component\Serializer\Attribute\Groups;
use League\HTMLToMarkdown\HtmlConverter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use Doctrine\ORM\Mapping as ORM;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\File;
use ControleOnline\Repository\TaskInterationRepository;

use DateTime;
use DateTimeInterface;

#[ORM\Table(name: 'task_interations')]

#[ORM\Entity(repositoryClass: TaskInterationRepository::class)]
#[ApiResource(
    formats: ['jsonld', 'json', 'html', 'jsonhal', 'csv' => 'text/csv'],
    normalizationContext: ['groups' => ['task_interaction:read']],
    denormalizationContext: ['groups' => ['task_interaction:write']],
    security: "is_granted('ROLE_HUMAN')",
    operations: [
        new GetCollection(security: "is_granted('ROLE_HUMAN')"),
        new Get(security: "is_granted('ROLE_HUMAN')"),
        new Post(security: "is_granted('ROLE_HUMAN')")
    ]
)]
#[ApiFilter(SearchFilter::class, properties: [
    'task' => 'exact',
    'task.id' => 'exact',
    'task.taskFor' => 'exact',
    'registeredBy' => 'exact',
    'type' => 'exact',
    'visibility' => 'exact',
    'read' => 'exact',
    'status' => 'exact'
])]
class TaskInteration
{
    #[ORM\Column(type: 'integer', nullable: false)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[Groups(['task_interaction:read'])]
    private $id;

    #[ORM\Column(type: 'string', length: 50, nullable: false)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $type;

    #[ORM\Column(name: 'visibility', type: 'string', length: 50, nullable: false)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $visibility;

    #[ORM\Column(name: 'status', type: 'string', length: 50, nullable: false, options: ['default' => 'done'])]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $status = 'done';

    #[ORM\Column(type: 'string', nullable: true)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $body;

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'registered_by_id', referencedColumnName: 'id', nullable: false)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $registeredBy;

    #[ORM\ManyToOne(targetEntity: Task::class)]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: true)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $task;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', referencedColumnName: 'id', nullable: true)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $file;

    #[ORM\Column(name: 'created_at', type: 'datetime', nullable: false, columnDefinition: 'DATETIME')]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $createdAt;

    #[ORM\Column(name: 'is_read', type: 'integer', nullable: false)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $read;

    #[ORM\Column(name: 'notified', type: 'integer', nullable: false)]
    #[Groups(['task_interaction:read', 'task_interaction:write'])]
    private $notified;

    /** Id of the message in the channel (WhatsApp wamid), app-community#1783. */
    #[ORM\Column(name: 'external_id', type: 'string', length: 191, nullable: true)]
    #[Groups(['task_interaction:read'])]
    private ?string $externalId = null;

    /** Delivery ticks: sent, delivered, read or failed (Meta webhook statuses). */
    #[ORM\Column(name: 'delivery_status', type: 'string', length: 20, nullable: true)]
    #[Groups(['task_interaction:read'])]
    private ?string $deliveryStatus = null;

    public function __construct()
    {
        $this->createdAt = new DateTime('now');
        $this->visibility = 'private';
        $this->status = 'done';
        $this->read = 0;
        $this->notified = 0;
    }

    public function getId()
    {
        return $this->id;
    }

    public function getType()
    {
        return $this->type;
    }

    public function setType($type): self
    {
        $this->type = $type;
        return $this;
    }

    public function getBody()
    {
        return $this->body;
    }

    public function setBody($body)
    {
        //        $converter = new HtmlConverter();
        //        $this->body = $converter->convert($body);
        $this->body = $body;
        return $this;
    }

    public function getRegisteredBy()
    {
        return $this->registeredBy;
    }

    public function setRegisteredBy($registeredBy): self
    {
        $this->registeredBy = $registeredBy;
        return $this;
    }

    public function getTask()
    {
        return $this->task;
    }

    public function setTask($task): self
    {
        $this->task = $task;
        return $this;
    }

    public function getFile()
    {
        return $this->file;
    }

    public function setFile($file): self
    {
        $this->file = $file;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatesAt(DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;
        return $this;
    }


    public function getVisibility()
    {
        return $this->visibility;
    }

    public function setVisibility($visibility): self
    {
        $this->visibility = $visibility;
        return $this;
    }

    public function getStatus()
    {
        return $this->status;
    }

    public function setStatus($status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getRead()
    {
        return $this->read;
    }

    public function setRead($read)
    {
        $this->read = $read;
        return $this;
    }

    public function getNotified()
    {
        return $this->notified;
    }

    public function setNotified($notified): self
    {
        $this->notified = $notified;

        return $this;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): self
    {
        $this->externalId = $externalId;

        return $this;
    }

    public function getDeliveryStatus(): ?string
    {
        return $this->deliveryStatus;
    }

    public function setDeliveryStatus(?string $deliveryStatus): self
    {
        $this->deliveryStatus = $deliveryStatus;

        return $this;
    }
}
