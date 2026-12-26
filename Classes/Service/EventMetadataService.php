<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Service;

use Nkfire\RescueReports\Domain\Model\Event;
use TYPO3\CMS\Core\MetaTag\MetaTagManagerRegistry;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Service\ImageService;

final class EventMetadataService
{
    public static function register(Event $event, string $canonicalUrl): void
    {
        $title = trim((string)$event->getTitle());
        $description = trim(preg_replace('/\s+/', ' ', strip_tags((string)$event->getDescription())) ?? '');
        $metaTagManager = GeneralUtility::makeInstance(MetaTagManagerRegistry::class);

        $metaTagManager->getManagerForProperty('og:title')->addProperty('og:title', $title);
        $metaTagManager->getManagerForProperty('og:type')->addProperty('og:type', 'article');
        $metaTagManager->getManagerForProperty('twitter:card')->addProperty('twitter:card', 'summary_large_image');
        $metaTagManager->getManagerForProperty('twitter:title')->addProperty('twitter:title', $title);

        if ($description !== '') {
            $metaTagManager->getManagerForProperty('og:description')->addProperty('og:description', $description);
            $metaTagManager->getManagerForProperty('twitter:description')->addProperty('twitter:description', $description);
        }

        $imageUri = self::getFirstEventImageUri($event);
        if ($imageUri !== '') {
            $metaTagManager->getManagerForProperty('og:image')->addProperty('og:image', $imageUri);
            $metaTagManager->getManagerForProperty('twitter:image')->addProperty('twitter:image', $imageUri);
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'NewsArticle',
            'headline' => $title,
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $canonicalUrl,
            ],
        ];

        if ($description !== '') {
            $schema['description'] = $description;
        }
        if ($event->getStart() instanceof \DateTimeInterface) {
            $schema['datePublished'] = $event->getStart()->format(DATE_ATOM);
        }

        if ($imageUri !== '') {
            $schema['image'] = $imageUri;
        }

        $pageRenderer = GeneralUtility::makeInstance(PageRenderer::class);
        $pageRenderer->addHeaderData(
            '<link rel="canonical" href="' . htmlspecialchars($canonicalUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
        );
        $pageRenderer->addHeaderData(
            '<script type="application/ld+json">' . json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . '</script>'
        );
    }

    private static function getFirstEventImageUri(Event $event): string
    {
        foreach ($event->getImages() as $image) {
            try {
                $imageUri = GeneralUtility::makeInstance(ImageService::class)->getImageUri($image, true);
            } catch (\Throwable $exception) {
                continue;
            }

            if ($imageUri !== '') {
                return $imageUri;
            }
        }

        return '';
    }
}
