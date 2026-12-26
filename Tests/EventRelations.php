<?php
declare(strict_types=1);

// Standalone CLI regression test with minimal Extbase doubles.
namespace {
    if (PHP_SAPI !== 'cli' || defined('TYPO3')) {
        exit;
    }
}
namespace Nkfire\RescueReports\Tests {
    abstract class EntityDouble {}
    class StorageDouble extends \SplObjectStorage {}
    class_alias(EntityDouble::class, \TYPO3\CMS\Extbase\DomainObject\AbstractEntity::class);
    class_alias(StorageDouble::class, \TYPO3\CMS\Extbase\Persistence\ObjectStorage::class);
}
namespace {
    use Nkfire\RescueReports\Domain\Model\Event;
    use Nkfire\RescueReports\Domain\Model\Type;
    use Nkfire\RescueReports\Utility\CompactListBuilder;
    use TYPO3\CMS\Extbase\Persistence\ObjectStorage;

    require __DIR__ . '/../Classes/Domain/Model/Event.php';
    require __DIR__ . '/../Classes/Domain/Model/Type.php';
    require __DIR__ . '/../Classes/Utility/CompactListBuilder.php';

    function verifyRelation(bool $ok, string $test): void
    {
        if (!$ok) {
            throw new RuntimeException($test);
        }
    }

    $reflection = new ReflectionClass(Event::class);
    $event = $reflection->newInstanceWithoutConstructor();
    verifyRelation(count($event->getKeywordEscalation()) === 0, 'Uninitialized event');
    $type = new Type();
    $type->setTitle('Brand');
    $loaded = new ObjectStorage();
    $loaded->attach($type);
    $event->setKeywordEscalation($loaded);
    $event->initializeObject();
    $event->initializeObject();
    verifyRelation($event->getKeywordEscalation() === $loaded, 'Preserve loaded relations');
    foreach (['Types', 'Images', 'Vehicles', 'Stations'] as $name) {
        verifyRelation(count($event->{'get' . $name}()) === 0, $name);
    }
    $event->setEnableKeywordEscalation(true);
    $list = (new CompactListBuilder())->build([['event' => $event]]);
    verifyRelation($list['years'][0]['months'][0]['items'][0]['keyword'] === 'Brand', 'Escalated keyword');
    $event->removeKeywordEscalation($type);
    verifyRelation(count($event->getKeywordEscalation()) === 0, 'Remove');
    $event = new Event();
    $event->addKeywordEscalation($type);
    verifyRelation($event->getKeywordEscalation()->contains($type), 'New event');
    echo "Event relations OK\n";
}
