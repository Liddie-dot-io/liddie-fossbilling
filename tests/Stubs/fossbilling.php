<?php

declare(strict_types=1);

/*
 * Minimal stand-ins for the FOSSBilling classes and functions the adapter glue touches
 * (Liddie.php, modules/Liddie, Platform/, Log/), with the same signatures as FOSSBilling
 * 0.8.9. Used by the unit tests of that glue and by PHPStan (phpstan-glue.neon). Never
 * shipped: the release zip contains only src/.
 */

namespace Pimple {
    if (!class_exists(Container::class, false)) {
        /** @implements \ArrayAccess<string, mixed> */
        class Container implements \ArrayAccess
        {
            /** @param array<string, mixed> $values */
            public function __construct(private array $values = [])
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                return \is_string($offset) && \array_key_exists($offset, $this->values);
            }

            public function offsetGet(mixed $offset): mixed
            {
                if (!\is_string($offset) || !\array_key_exists($offset, $this->values)) {
                    throw new \InvalidArgumentException('Unknown service ' . (\is_string($offset) ? $offset : '?'));
                }

                return $this->values[$offset];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                if (\is_string($offset)) {
                    $this->values[$offset] = $value;
                }
            }

            public function offsetUnset(mixed $offset): void
            {
                if (\is_string($offset)) {
                    unset($this->values[$offset]);
                }
            }
        }
    }
}

namespace FOSSBilling {
    if (!interface_exists(InjectionAwareInterface::class, false)) {
        interface InjectionAwareInterface
        {
            public function setDi(\Pimple\Container $di): void;

            public function getDi(): ?\Pimple\Container;
        }
    }

    if (!class_exists(Exception::class, false)) {
        class Exception extends \Exception
        {
            /** @param array<string, mixed>|null $variables */
            public function __construct(string $message, ?array $variables = null, int $code = 0, bool $protected = false)
            {
                $text = $variables === null ? $message : strtr($message, array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $variables));
                parent::__construct($text, $code);
            }
        }
    }
}

namespace FOSSBilling {
    if (!class_exists(InformationException::class, false)) {
        class InformationException extends Exception
        {
        }
    }
}

namespace FOSSBilling\Api {
    if (!class_exists(AbstractApi::class, false)) {
        abstract class AbstractApi implements \FOSSBilling\InjectionAwareInterface
        {
            protected ?\Pimple\Container $di = null;

            public function setDi(\Pimple\Container $di): void
            {
                $this->di = $di;
            }

            public function getDi(): ?\Pimple\Container
            {
                return $this->di;
            }

            public function checkPermissions(string $module, string $permission): void
            {
            }

            public function getService(): mixed
            {
                return null;
            }
        }
    }
}

namespace Symfony\Component\Console\Attribute {
    if (!class_exists(AsCommand::class, false)) {
        #[\Attribute(\Attribute::TARGET_CLASS)]
        class AsCommand
        {
            public function __construct(public string $name, public ?string $description = null, public bool $hidden = false)
            {
            }
        }
    }
}

namespace Symfony\Component\Console\Input {
    if (!interface_exists(InputInterface::class, false)) {
        interface InputInterface
        {
        }
    }
}

namespace Symfony\Component\Console\Output {
    if (!interface_exists(OutputInterface::class, false)) {
        interface OutputInterface
        {
            public function writeln(string $messages): void;
        }
    }
}

namespace Symfony\Component\Console\Command {
    if (!class_exists(Command::class, false)) {
        class Command
        {
            public const SUCCESS = 0;
            public const FAILURE = 1;

            protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int
            {
                return self::SUCCESS;
            }
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    if (!class_exists(Response::class, false)) {
        class Response
        {
        }
    }

    if (!class_exists(RedirectResponse::class, false)) {
        class RedirectResponse extends Response
        {
            public function __construct(private readonly string $url, public readonly int $status = 302)
            {
            }

            public function getTargetUrl(): string
            {
                return $this->url;
            }
        }
    }
}

namespace {
    if (!function_exists('emitResponse')) {
        /**
         * FOSSBilling's load.php sends the response and exits. The stand-in throws instead, so a
         * test sees what would have been sent.
         */
        function emitResponse(\Symfony\Component\HttpFoundation\Response $response): never
        {
            throw new \RuntimeException('emitResponse ' . ($response instanceof \Symfony\Component\HttpFoundation\RedirectResponse ? $response->status . ' ' . $response->getTargetUrl() : 'response'));
        }
    }

    if (!class_exists(Box_App::class, false)) {
        class Box_App
        {
            /** @param array<string, mixed> $values */
            public function get(string $url, string $method, array $values, string $class): void
            {
            }

            /** @param array<string, mixed> $values */
            public function render(string $fileName, array $values = []): string
            {
                return '';
            }
        }
    }

    if (!class_exists(Payment_Exception::class, false)) {
        class Payment_Exception extends FOSSBilling\Exception
        {
            /** @param array<string, mixed>|null $variables */
            public function __construct(string $message, ?array $variables = null, int $code = 0)
            {
                parent::__construct($message, $variables, $code, true);
            }
        }
    }

    if (!class_exists(Box_Event::class, false)) {
        class Box_Event
        {
            public function __construct(private readonly ?\Pimple\Container $di = null)
            {
            }

            public function getDi(): ?\Pimple\Container
            {
                return $this->di;
            }
        }
    }

    if (!function_exists('__trans')) {
        /** @param array<string, mixed>|null $values */
        function __trans(string $msgid, ?array $values = null): string
        {
            return $values === null ? $msgid : strtr($msgid, array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $values));
        }
    }

    if (!defined('SYSTEM_URL')) {
        define('SYSTEM_URL', 'https://billing.example/');
    }
}
