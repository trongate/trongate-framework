<?php
/**
 * Marks a controller class or controller method as stateless.
 *
 * By default, Trongate starts a PHP session before invoking a controller method
 * to preserve standard stateful behavior. Applying #[Stateless] to a controller
 * class skips automatic session startup for every method in that controller;
 * applying it to a specific method skips automatic session startup for that
 * method only.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Stateless {

    /**
     * Determine whether a controller class or method is marked #[Stateless].
     *
     * @param string $class Controller class name.
     * @param string $method Method name on the controller.
     * @return bool True if automatic session startup should be skipped.
     */
    public static function is_stateless(string $class, string $method): bool {
        if (method_exists($class, $method)) {
            return self::is_stateless_method($class, new \ReflectionMethod($class, $method));
        }

        return self::is_stateless_class($class);
    }

    /**
     * Determine whether a controller class or reflected method is marked #[Stateless].
     *
     * Accepts an existing ReflectionMethod instance to avoid constructing a
     * second one when the caller has already reflected on the method.
     *
     * @param string $class Controller class name.
     * @param \ReflectionMethod $method Reflected controller method.
     * @return bool True if automatic session startup should be skipped.
     */
    public static function is_stateless_method(string $class, \ReflectionMethod $method): bool {
        if (!empty($method->getAttributes(self::class))) {
            return true;
        }

        return self::is_stateless_class($class);
    }

    /**
     * Determine whether a controller class (or any parent class) is marked #[Stateless].
     *
     * @param string $class Controller class name.
     * @return bool True if automatic session startup should be skipped.
     */
    public static function is_stateless_class(string $class): bool {
        $ref_class = new \ReflectionClass($class);
        while ($ref_class !== false) {
            if (!empty($ref_class->getAttributes(self::class))) {
                return true;
            }
            $ref_class = $ref_class->getParentClass();
        }

        return false;
    }

}
