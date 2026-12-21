<?php

declare(strict_types=1);

namespace SumoCoders\FrameworkCoreBundle\EventListener;

use Doctrine\Persistence\Proxy;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use SumoCoders\FrameworkCoreBundle\Attribute\HasMeta;
use SumoCoders\FrameworkCoreBundle\Entity\Meta;
use SumoCoders\FrameworkCoreBundle\Service\MetaContext;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;

final readonly class MetaContextListener
{
    public function __construct(
        private MetaContext $metaContext,
    ) {
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $route = $event->getRequest()->attributes->getString('_route');
        if (str_starts_with($route, '_')) {
            return;
        }

        // @mago-expect analysis:mixed-assignment
        foreach ($event->getNamedArguments() as $name => $argument) {
            if (!is_object($argument)) {
                continue;
            }

            $reflection = new ReflectionClass($argument);
            if ($argument instanceof Proxy) {
                $reflection = $reflection->getParentClass();

                if ($reflection === false) {
                    continue;
                }
            }

            $attributes = $reflection->getAttributes(HasMeta::class);

            if (count($attributes) === 0) {
                continue;
            }

            $hasMeta = $attributes[0]->newInstance();
            // @mago-expect analysis:mixed-assignment
            $meta = $this->readMember($argument, $hasMeta->meta);
            if (!$meta instanceof Meta) {
                return;
            }

            $routeParam = $event->getRequest()->attributes->getString($name);
            // @mago-expect analysis:mixed-assignment
            $slug = $this->readMember($argument, $hasMeta->slug);
            if ($routeParam === $slug) {
                $this->metaContext->setMeta($meta);
            }

            return;
        }
    }

    /**
     * Calls a declared public method of that name (magic __call() is ignored); falls back to a publicly readable
     * property of that name; otherwise null.
     */
    private function readMember(object $object, string $name): mixed
    {
        if (method_exists($object, $name) && new ReflectionMethod($object, $name)->isPublic()) {
            // @mago-expect analysis:string-member-selector
            return $object->{$name}();
        }

        if (property_exists($object, $name)) {
            $property = new ReflectionProperty($object, $name);
            // Lazy (e.g. Doctrine proxy) properties report as uninitialized; reading them triggers the load.
            if ($property->isPublic() && ($property->isInitialized($object) || $property->isLazy($object))) {
                // @mago-expect analysis:string-member-selector
                return $object->{$name};
            }
        }

        return null;
    }
}
