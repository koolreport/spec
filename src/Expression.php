<?php
/**
 * Safe expressions for report specs: parsed and evaluated without eval(), so a spec (which may
 * be written by an AI assistant or an end user) can never run PHP.
 *
 * Syntax
 *   numbers 12, 3.5; strings 'text' or "text"; true, false, null
 *   columns by name: price, qty; any name with [brackets]: [unit price]
 *   arithmetic + - * / %, text join &, comparisons == != < <= > >=, and or not, a ? b : c
 *   functions: round(x[, decimals]) floor ceil abs min max if(cond, a, b) coalesce(a, b, ...)
 *              concat(a, b, ...) upper lower trim length substr(s, start[, length])
 *              year(date) month(date) day(date) date(date, format) number(x[, decimals])
 *              param('name'): a report param ('period.start' / 'period.end' for a date range)
 *              and the functions the developer registers in PHP (SpecReport option
 *              "extensions" => array("functions" => array("vat" => function ($amount) {...})))
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

/**
 * @internal Not part of the stable API: it may change in a 1.x release
 */
class Expression
{
    protected static $functions = array(
        "round" => array(1, 2), "floor" => array(1, 1), "ceil" => array(1, 1), "abs" => array(1, 1),
        "min" => array(1, 99), "max" => array(1, 99), "if" => array(3, 3), "coalesce" => array(1, 99),
        "concat" => array(1, 99), "upper" => array(1, 1), "lower" => array(1, 1), "trim" => array(1, 1),
        "length" => array(1, 1), "substr" => array(2, 3), "year" => array(1, 1), "month" => array(1, 1),
        "day" => array(1, 1), "date" => array(2, 2), "number" => array(1, 2), "param" => array(1, 1),
        "daysBetween" => array(2, 2), "today" => array(0, 0),
    );

    protected $tokens;
    protected $pos;
    protected $source;
    protected $extensions = array();

    /**
     * The built-in function names (registered functions cannot reuse them)
     *
     * @return array
     */
    public static function functionNames()
    {
        return array_keys(static::$functions);
    }

    /**
     * Parse an expression into a function of a row
     *
     * @param string      $source    The expression
     * @param Params|null $params    Values for param('name')
     * @param array       $functions Functions registered by the developer: name => callable
     *
     * @return \Closure function(array $row): mixed
     * @throws SpecException When the expression is not valid
     */
    public static function compile($source, $params = null, $functions = array())
    {
        $ast = static::parse($source, array_keys($functions));
        if ($params !== null) {
            $ast = static::bindParams($ast, $params);
        }
        if ($functions) {
            $ast = static::bindFunctions($ast, $functions);
        }
        return function ($row) use ($ast) {
            return Expression::evaluate($ast, $row);
        };
    }

    /**
     * Parse an expression into a syntax tree
     *
     * @param string $source     The expression
     * @param array  $extensions Names of functions registered by the developer
     *
     * @return array The tree
     * @throws SpecException When the expression is not valid
     */
    public static function parse($source, $extensions = array())
    {
        $parser = new static();
        $parser->extensions = array_map("strtolower", $extensions);
        $parser->source = (string)$source;
        $parser->tokens = $parser->tokenize($parser->source);
        $parser->pos = 0;
        $ast = $parser->ternary();
        if ($parser->peek() !== null) {
            $parser->fail("unexpected \"" . $parser->peek()[1] . "\"");
        }
        return $ast;
    }

    /**
     * The column names an expression reads
     *
     * @param array $ast A parsed expression
     *
     * @return array Column names
     */
    public static function columns($ast)
    {
        return static::collect($ast, "col");
    }

    /**
     * The report params an expression reads with param('name'), e.g. "period.start"
     *
     * @param array $ast A parsed expression
     *
     * @return array References without "@"
     */
    public static function params($ast)
    {
        return static::collect($ast, "param");
    }

    /**
     * The registered functions an expression calls
     *
     * @param array $ast A parsed expression
     *
     * @return array Names
     */
    public static function extensions($ast)
    {
        return static::collect($ast, "ext");
    }

    /**
     * Replace calls to registered functions with the function itself. Until then such a call
     * evaluates to null: a name in a spec never calls anything by that name.
     *
     * @param array $ast       A parsed expression
     * @param array $functions name => callable
     *
     * @return array
     */
    public static function bindFunctions($ast, $functions)
    {
        $byName = array_change_key_case($functions, CASE_LOWER);
        $bind = function ($node) use ($byName, &$bind) {
            if ($node[0] !== "ext" || !isset($byName[$node[1]])) {
                return null;
            }
            $callable = $byName[$node[1]];
            $args = array();
            foreach ($node[2] as $arg) {
                $args[] = Expression::map($arg, $bind);
            }
            return array("extfn", function ($values) use ($callable) {
                return call_user_func_array($callable, $values);
            }, $args);
        };
        return static::map($ast, $bind);
    }

    /**
     * Replace param('name') with its value
     *
     * @param array  $ast    A parsed expression
     * @param Params $params The report's params
     *
     * @return array
     */
    public static function bindParams($ast, $params)
    {
        return static::map($ast, function ($node) use ($params) {
            if ($node[0] === "call" && $node[1] === "today") {
                return array("lit", $params->today()->format("Y-m-d"));   // the report's today (option "today")
            }
            return $node[0] === "param" ? array("lit", $params->get($node[1])) : null;
        });
    }

    /**
     * The values of one kind of node in an expression ("col", "param", "ext"), each once
     */
    protected static function collect($ast, $kind)
    {
        $names = $ast[0] === $kind ? array($ast[1]) : array();
        foreach (array_slice($ast, 1) as $part) {
            // an operand is a node; a function's arguments are a list of nodes
            foreach (is_array($part) && isset($part[0]) && is_string($part[0]) ? array($part) : (is_array($part) ? $part : array()) as $child) {
                if (is_array($child)) {
                    $names = array_merge($names, static::collect($child, $kind));
                }
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * An expression with nodes replaced: $replace returns a node's replacement, or null to keep it (and look inside)
     */
    protected static function map($ast, $replace)
    {
        $replaced = $replace($ast);
        if ($replaced !== null) {
            return $replaced;
        }
        foreach ($ast as $i => $part) {
            if ($i > 0 && is_array($part) && isset($part[0]) && is_string($part[0])) {
                $ast[$i] = static::map($part, $replace);
            } elseif ($i > 0 && is_array($part)) {
                foreach ($part as $j => $arg) {
                    $ast[$i][$j] = static::map($arg, $replace);
                }
            }
        }
        return $ast;
    }

    protected function fail($message)
    {
        throw new SpecException("Expression \"" . $this->source . "\": " . $message);
    }

    protected function tokenize($s)
    {
        $tokens = array();
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;
            } elseif (ctype_digit($c) || ($c === "." && $i + 1 < $n && ctype_digit($s[$i + 1]))) {
                preg_match('/\G\d*\.?\d+(?:[eE][+-]?\d+)?|\G\d+/', $s, $m, 0, $i);
                $tokens[] = array("num", $m[0] + 0);
                $i += strlen($m[0]);
            } elseif ($c === "'" || $c === '"') {
                $j = $i + 1;
                $text = "";
                while ($j < $n && $s[$j] !== $c) {
                    if ($s[$j] === "\\" && $j + 1 < $n) {
                        $j++;
                    }
                    $text .= $s[$j];
                    $j++;
                }
                if ($j >= $n) {
                    $this->fail("unterminated string");
                }
                $tokens[] = array("str", $text);
                $i = $j + 1;
            } elseif ($c === "[") {
                $j = strpos($s, "]", $i);
                if ($j === false) {
                    $this->fail("missing ]");
                }
                $tokens[] = array("col", substr($s, $i + 1, $j - $i - 1));
                $i = $j + 1;
            } elseif (ctype_alpha($c) || $c === "_") {
                preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $s, $m, 0, $i);
                $word = $m[0];
                $lower = strtolower($word);
                if (in_array($lower, array("and", "or", "not"))) {
                    $tokens[] = array("op", $lower);
                } elseif (in_array($lower, array("true", "false", "null"))) {
                    $tokens[] = array("lit", $lower === "null" ? null : $lower === "true");
                } else {
                    $tokens[] = array("name", $word);
                }
                $i += strlen($word);
            } else {
                $two = substr($s, $i, 2);
                if (in_array($two, array("==", "!=", "<=", ">=", "&&", "||"))) {
                    $map = array("&&" => "and", "||" => "or");
                    $tokens[] = array("op", isset($map[$two]) ? $map[$two] : $two);
                    $i += 2;
                } elseif (strpos("+-*/%&<>!?:(),", $c) !== false) {
                    $tokens[] = array("op", $c === "!" ? "not" : $c);
                    $i++;
                } else {
                    $this->fail("unexpected character \"$c\"");
                }
            }
        }
        return $tokens;
    }

    protected function peek()
    {
        return isset($this->tokens[$this->pos]) ? $this->tokens[$this->pos] : null;
    }

    protected function accept($op)
    {
        $t = $this->peek();
        if ($t !== null && $t[0] === "op" && $t[1] === $op) {
            $this->pos++;
            return true;
        }
        return false;
    }

    protected function expect($op)
    {
        if (!$this->accept($op)) {
            $t = $this->peek();
            $this->fail("expected \"$op\"" . ($t ? " before \"" . (is_scalar($t[1]) ? $t[1] : "") . "\"" : " at the end"));
        }
    }

    protected function ternary()
    {
        $cond = $this->orExpr();
        if ($this->accept("?")) {
            $a = $this->ternary();
            $this->expect(":");
            $b = $this->ternary();
            return array("if", $cond, $a, $b);
        }
        return $cond;
    }

    protected function orExpr()
    {
        $left = $this->andExpr();
        while ($this->accept("or")) {
            $left = array("or", $left, $this->andExpr());
        }
        return $left;
    }

    protected function andExpr()
    {
        $left = $this->notExpr();
        while ($this->accept("and")) {
            $left = array("and", $left, $this->notExpr());
        }
        return $left;
    }

    protected function notExpr()
    {
        if ($this->accept("not")) {
            return array("not", $this->notExpr());
        }
        return $this->comparison();
    }

    protected function comparison()
    {
        $left = $this->additive();
        foreach (array("==", "!=", "<=", ">=", "<", ">") as $op) {
            if ($this->accept($op)) {
                return array("cmp", $op, $left, $this->additive());
            }
        }
        return $left;
    }

    protected function additive()
    {
        $left = $this->multiplicative();
        while (true) {
            foreach (array("+", "-", "&") as $op) {
                if ($this->accept($op)) {
                    $left = array("bin", $op, $left, $this->multiplicative());
                    continue 2;
                }
            }
            return $left;
        }
    }

    protected function multiplicative()
    {
        $left = $this->unary();
        while (true) {
            foreach (array("*", "/", "%") as $op) {
                if ($this->accept($op)) {
                    $left = array("bin", $op, $left, $this->unary());
                    continue 2;
                }
            }
            return $left;
        }
    }

    protected function unary()
    {
        if ($this->accept("-")) {
            return array("neg", $this->unary());
        }
        return $this->primary();
    }

    protected function primary()
    {
        $t = $this->peek();
        if ($t === null) {
            $this->fail("unexpected end");
        }
        $this->pos++;
        switch ($t[0]) {
        case "num":
        case "str":
        case "lit":
            return array("lit", $t[1]);
        case "col":
            return array("col", $t[1]);
        case "name":
            if ($this->accept("(")) {
                $name = strtolower($t[1]);
                foreach (array_keys(static::$functions) as $known) {   // names are not case-sensitive: daysBetween
                    if (strtolower($known) === $name) {
                        $name = $known;
                    }
                }
                if (!isset(static::$functions[$name]) && in_array($name, $this->extensions, true)) {
                    $args = array();
                    if (!$this->accept(")")) {
                        do {
                            $args[] = $this->ternary();
                        } while ($this->accept(","));
                        $this->expect(")");
                    }
                    return array("ext", $name, $args);
                }
                if (!isset(static::$functions[$name])) {
                    $this->fail("unknown function \"{$t[1]}\" (available: " . implode(", ", array_keys(static::$functions)) . ")");
                }
                $args = array();
                if (!$this->accept(")")) {
                    do {
                        $args[] = $this->ternary();
                    } while ($this->accept(","));
                    $this->expect(")");
                }
                list($min, $max) = static::$functions[$name];
                if (count($args) < $min || count($args) > $max) {
                    $this->fail("$name() takes " . ($min === $max ? $min : "$min to $max") . " argument(s), " . count($args) . " given");
                }
                if ($name === "param") {
                    if ($args[0][0] !== "lit" || !is_string($args[0][1]) || !preg_match('/^[A-Za-z_]\w*(\.(start|end))?$/', $args[0][1])) {
                        $this->fail("param() takes a param name in quotes, e.g. param('minimum') or param('period.start')");
                    }
                    return array("param", $args[0][1]);
                }
                return array("call", $name, $args);
            }
            return array("col", $t[1]);
        case "op":
            if ($t[1] === "(") {
                $inner = $this->ternary();
                $this->expect(")");
                return $inner;
            }
        }
        $this->fail("unexpected \"" . $t[1] . "\"");
    }

    /**
     * Evaluate a parsed expression for a row
     *
     * @param array $ast The tree from parse()
     * @param array $row Column => value
     *
     * @return mixed
     */
    public static function evaluate($ast, $row)
    {
        switch ($ast[0]) {
        case "lit":
            return $ast[1];
        case "col":
            return array_key_exists($ast[1], $row) ? $row[$ast[1]] : null;
        case "neg":
            $v = static::evaluate($ast[1], $row);
            return $v === null ? null : -static::num($v);
        case "not":
            return !static::evaluate($ast[1], $row);
        case "and":
            return static::evaluate($ast[1], $row) && static::evaluate($ast[2], $row);
        case "or":
            return static::evaluate($ast[1], $row) || static::evaluate($ast[2], $row);
        case "if":
            return static::evaluate($ast[1], $row) ? static::evaluate($ast[2], $row) : static::evaluate($ast[3], $row);
        case "cmp":
            $a = static::evaluate($ast[2], $row);
            $b = static::evaluate($ast[3], $row);
            switch ($ast[1]) {
            case "==": return $a == $b;
            case "!=": return $a != $b;
            case "<": return $a < $b;
            case "<=": return $a <= $b;
            case ">": return $a > $b;
            case ">=": return $a >= $b;
            }
            break;
        case "bin":
            $a = static::evaluate($ast[2], $row);
            $b = static::evaluate($ast[3], $row);
            if ($ast[1] === "&") {
                return (string)$a . (string)$b;
            }
            if ($a === null || $b === null) {
                return null;
            }
            $a = static::num($a);
            $b = static::num($b);
            switch ($ast[1]) {
            case "+": return $a + $b;
            case "-": return $a - $b;
            case "*": return $a * $b;
            case "/": return $b == 0 ? null : $a / $b;
            case "%": return $b == 0 ? null : fmod($a, $b);
            }
            break;
        case "call":
            $args = array();
            foreach ($ast[2] as $arg) {
                $args[] = static::evaluate($arg, $row);
            }
            return static::call($ast[1], $args);
        case "extfn":
            // a registered function, bound by bindFunctions(); an unbound "ext" call falls through to null
            if ($ast[1] instanceof \Closure) {
                $args = array();
                foreach ($ast[2] as $arg) {
                    $args[] = static::evaluate($arg, $row);
                }
                return call_user_func($ast[1], $args);
            }
            return null;
        }
        return null;
    }

    protected static function num($v)
    {
        return is_numeric($v) ? $v + 0 : 0;
    }

    /**
     * What an expression gives, read from its parsed form: "string" (text literals, "&", the text functions,
     * if or coalesce with a text branch), "number", or null when it depends on a column or a registered function
     *
     * @param array $ast A parsed expression, params bound (bindParams) or not
     *
     * @return string|null
     */
    public static function resultType($ast)
    {
        switch ($ast[0]) {
        case "lit":
            if (is_string($ast[1])) {
                return is_numeric($ast[1]) ? "number" : "string";
            }
            return is_int($ast[1]) || is_float($ast[1]) || is_bool($ast[1]) ? "number" : null;
        case "bin":
            return $ast[1] === "&" ? "string" : "number";
        case "neg":
        case "not":
        case "and":
        case "or":
        case "cmp":
            return "number";
        case "if":
            return static::eitherType(array($ast[2], $ast[3]));
        case "call":
            if (in_array($ast[1], array("concat", "upper", "lower", "trim", "substr", "date", "number", "today"), true)) {
                return "string";
            }
            if ($ast[1] === "if") {
                return static::eitherType(array($ast[2][1], $ast[2][2]));
            }
            if ($ast[1] === "coalesce") {
                return static::eitherType($ast[2]);
            }
            return $ast[1] === "param" ? null : "number";
        }
        return null;   // a column, a registered function
    }

    protected static function eitherType($branches)
    {
        $types = array_map(array(get_called_class(), "resultType"), $branches);
        if (in_array("string", $types, true)) {
            return "string";
        }
        return in_array("number", $types, true) ? "number" : null;
    }

    /**
     * Whole days from one date to another (negative when "to" is earlier); null when either is not a date.
     * Times of day are ignored.
     */
    public static function daysBetween($from, $to)
    {
        $a = $from === null || $from === "" ? false : strtotime((string)$from);
        $b = $to === null || $to === "" ? false : strtotime((string)$to);
        if ($a === false || $b === false) {
            return null;
        }
        return (int)round((strtotime(date("Y-m-d", $b) . " UTC") - strtotime(date("Y-m-d", $a) . " UTC")) / 86400);
    }

    protected static function call($name, $a)
    {
        switch ($name) {
        case "round": return $a[0] === null ? null : round(static::num($a[0]), isset($a[1]) ? (int)$a[1] : 0);
        case "floor": return $a[0] === null ? null : floor(static::num($a[0]));
        case "ceil": return $a[0] === null ? null : ceil(static::num($a[0]));
        case "abs": return $a[0] === null ? null : abs(static::num($a[0]));
        case "min": return min(array_map(array(get_called_class(), "num"), $a));
        case "max": return max(array_map(array(get_called_class(), "num"), $a));
        case "if": return $a[0] ? $a[1] : $a[2];
        case "coalesce":
            foreach ($a as $v) {
                if ($v !== null && $v !== "") {
                    return $v;
                }
            }
            return null;
        case "concat": return implode("", array_map("strval", $a));
        case "upper": return strtoupper((string)$a[0]);
        case "lower": return strtolower((string)$a[0]);
        case "trim": return trim((string)$a[0]);
        case "length": return strlen((string)$a[0]);
        case "substr": return isset($a[2]) ? substr((string)$a[0], (int)$a[1], (int)$a[2]) : substr((string)$a[0], (int)$a[1]);
        case "year":
        case "month":
        case "day":
            $t = $a[0] === null ? false : strtotime((string)$a[0]);
            return $t === false ? null : (int)date(array("year" => "Y", "month" => "n", "day" => "j")[$name], $t);
        case "date":
            $t = $a[0] === null ? false : strtotime((string)$a[0]);
            return $t === false ? null : date((string)$a[1], $t);
        case "number": return $a[0] === null ? null : number_format(static::num($a[0]), isset($a[1]) ? (int)$a[1] : 0);
        case "today": return date("Y-m-d");   // without a report; compile() with params gives the report's today
        case "daysBetween": return static::daysBetween($a[0], $a[1]);
        }
        return null;
    }
}
