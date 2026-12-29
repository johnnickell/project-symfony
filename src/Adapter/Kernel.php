<?php

declare(strict_types=1);

namespace App\Adapter;

use App\Adapter\DependencyInjection\LazyMessagingServiceVisibilityCompilerPass;
use App\Adapter\Persistence\Mapping\Access\DoctrineGrantMapping;
use Fight\Common\Adapter\ServiceContainer\Symfony\CommandFilterCompilerPass;
use Fight\Common\Adapter\ServiceContainer\Symfony\CommandHandlerCompilerPass;
use Fight\Common\Adapter\ServiceContainer\Symfony\EventSubscriberCompilerPass;
use Fight\Common\Adapter\ServiceContainer\Symfony\QueryFilterCompilerPass;
use Fight\Common\Adapter\ServiceContainer\Symfony\QueryHandlerCompilerPass;
use Fight\Common\Adapter\ServiceContainer\Symfony\TemplateHelperCompilerPass;
use Fight\Common\Application\Messaging\Command\CommandFilter;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Application\Messaging\Event\EventSubscriber;
use Fight\Common\Application\Messaging\Query\QueryFilter;
use Fight\Common\Application\Messaging\Query\QueryHandler;
use Fight\Common\Application\Templating\TemplateHelper;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\RequestMatcher\ExpressionRequestMatcher;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 * Class Kernel
 */
final class Kernel extends BaseKernel
{
    /**
     * @inheritDoc
     */
    public function registerBundles(): iterable
    {
        /**
         * @var array<class-string, array<string, bool>> $bundles
         */
        $bundles = require dirname(__DIR__, 2).'/config/bundles.php';

        foreach ($bundles as $class => $environments) {
            if (($environments['all'] ?? false) || ($environments[$this->environment] ?? false)) {
                yield new $class();
            }
        }
    }

    /**
     * Configures project-owned service definitions
     */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->import(dirname(__DIR__, 2).'/config/parameters/paths.php');
        $container->import(dirname(__DIR__, 2).'/config/packages/*.php');
        if (is_dir(dirname(__DIR__, 2).'/config/packages/'.$this->environment)) {
            $container->import(dirname(__DIR__, 2).'/config/packages/'.$this->environment.'/*.php');
        }

        $container->import(dirname(__DIR__, 2).'/config/services.php');
        $container->import(dirname(__DIR__, 2).'/config/common/*.php');
        $container->import(dirname(__DIR__, 2).'/config/access/*.php');
        $container->import(dirname(__DIR__, 2).'/config/application/*.php');

        if ($this->environment === 'test') {
            $container->import(dirname(__DIR__, 2).'/config/services_test.php');
        }
    }

    /**
     * @inheritDoc
     */
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->registerForAutoconfiguration(CommandHandler::class)
            ->addTag('common.command_handler');
        $container->registerForAutoconfiguration(CommandFilter::class)->addTag('common.command_filter');
        $container->registerForAutoconfiguration(EventSubscriber::class)
            ->addTag('common.event_subscriber');
        $container->registerForAutoconfiguration(QueryHandler::class)
            ->addTag('common.query_handler');
        $container->registerForAutoconfiguration(QueryFilter::class)->addTag('common.query_filter');
        $container->registerForAutoconfiguration(TemplateHelper::class)->addTag('common.template_helper');

        $container->addCompilerPass(
            new LazyMessagingServiceVisibilityCompilerPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION
        );

        $container->addCompilerPass(new CommandFilterCompilerPass());
        $container->addCompilerPass(new CommandHandlerCompilerPass());
        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->addCompilerPass(new QueryFilterCompilerPass());
        $container->addCompilerPass(new QueryHandlerCompilerPass());
        $container->addCompilerPass(new TemplateHelperCompilerPass());

        $container->addCompilerPass(new class implements CompilerPassInterface {
            /**
             * Adds application-owned mapping for external package classes
             */
            public function process(ContainerBuilder $container): void
            {
                $container->register(DoctrineGrantMapping::class, DoctrineGrantMapping::class);
                $container->getDefinition('doctrine.orm.default_metadata_driver')->addMethodCall(
                    'addDriver',
                    [new Reference(DoctrineGrantMapping::class), DoctrineGrantMapping::PACKAGE_NAMESPACE]
                );
            }
        });

        if ($this->environment === 'dev') {
            // Remove tags before FrameworkBundle's ProfilerPass registers the collectors.
            $container->addCompilerPass(new class implements CompilerPassInterface {
                /**
                 * Keeps local profiling on the homepage and limits it to timing and memory
                 */
                public function process(ContainerBuilder $container): void
                {
                    $container->register('.homepage_profiler.expression_language', ExpressionLanguage::class);
                    $container->register('.homepage_profiler.matcher', ExpressionRequestMatcher::class)
                        ->setArguments([
                            new Reference('.homepage_profiler.expression_language'),
                            'request.getRealMethod() === "GET" and request.getRequestUri() === "/"'
                        ]);
                    $container->getDefinition('profiler_listener')
                        ->replaceArgument(2, new Reference('.homepage_profiler.matcher'));
                    $container->removeDefinition('console_profiler_listener');
                    foreach (array_keys($container->findTaggedServiceIds('data_collector')) as $id) {
                        if (!in_array($id, ['data_collector.time', 'data_collector.memory'], true)) {
                            $container->getDefinition($id)->clearTag('data_collector')
                                ->clearTag('kernel.event_subscriber')->clearTag('kernel.event_listener');
                        }
                    }
                }
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        }
    }
}
