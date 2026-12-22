<?php

declare(strict_types=1);

namespace App\Support\ApiToken;

use App\Exceptions\ApiToken\TokenVariableReservedException;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Variable names a personal access token may not create, change, or delete,
 * because they decide what a build or a container runs or loads instead of
 * being read by the app. A Console session may: whoever uses it can already
 * change the project's commands, which no token can.
 *
 * This narrows what a token can do; it does not make `variables:write` with
 * `deploy` safe to hand out. An app reads its own variables too (a proxy, a
 * database host, a feature flag), and no list can know those. See
 * docs/TOKEN_API.md, "Variabel".
 */
final class TokenReservedVariable
{
    /**
     * Exact names, or a prefix when it ends in `*`; case-sensitive, as
     * EnvironmentVariable::KEY_PATTERN only allows uppercase. A name belongs
     * here when setting it alone, without a change to the repository, makes
     * the builder, loader, shell, language runtime, package manager, or web
     * server that Railpack or a common base image brings run a command, load
     * a file or module, or fetch code from somewhere else. A prefix is used
     * where the whole family configures such a tool, so a setting added later
     * is covered; exact names where the family also holds ordinary app
     * settings (`GIT_SHA`, `PYTHONUNBUFFERED`, `DOTNET_ENVIRONMENT`).
     *
     * @var list<string>
     */
    public const PATTERNS = [
        // The builder: commands, packages, and config file; and mise, which it installs toolchains with.
        'RAILPACK_*', 'MISE_*',
        // The dynamic loader and libc, for every process: preloaded libraries, search paths, converters, OpenSSL modules.
        'LD_*', 'GCONV_PATH', 'GLIBC_TUNABLES', 'OPENSSL_CONF', 'OPENSSL_ENGINES', 'OPENSSL_MODULES',
        // Shells: startup files, what a command name resolves to, and where rc files are read from.
        'BASH_ENV', 'ENV', 'PATH', 'SHELL', 'IFS', 'SHELLOPTS', 'BASHOPTS', 'PS4', 'PROMPT_COMMAND', 'ZDOTDIR', 'HOME', 'XDG_CONFIG_HOME',
        // Node.js and Bun.
        'NODE_OPTIONS', 'NODE_PATH', 'NODE_REPL_EXTERNAL_MODULE', 'BUN_OPTIONS', 'BUN_INSPECT*', 'BUN_CONFIG_*',
        // JavaScript package managers: options passed to Node, the script shell, and the registry.
        'NPM_CONFIG_*', 'PNPM_CONFIG_*', 'YARN_*', 'COREPACK_*',
        // Python, its package managers, the module Flask's CLI imports, and extra arguments of the common servers.
        'PYTHONSTARTUP', 'PYTHONPATH', 'PYTHONHOME', 'PYTHONUSERBASE', 'PYTHONPLATLIBDIR', 'PYTHONPYCACHEPREFIX', 'PYTHONEXECUTABLE',
        'PYTHONINSPECT', 'PYTHONWARNINGS', 'PYTHONBREAKPOINT', 'PIP_*', 'UV_*', 'POETRY_*', 'FLASK_APP', 'GUNICORN_CMD_ARGS', 'UVICORN_APP_DIR',
        // Perl and Ruby.
        'PERL5OPT', 'PERL5LIB', 'PERLLIB', 'PERL5DB', 'RUBYOPT', 'RUBYLIB', 'GEM_HOME', 'GEM_PATH', 'GEMRC', 'BUNDLE_*',
        // PHP: extra ini files (`auto_prepend_file`, `extension`), Composer's home and file.
        'PHPRC', 'PHP_INI_SCAN_DIR', 'COMPOSER', 'COMPOSER_HOME',
        // FrankenPHP and Caddy, which put these into the web server's configuration.
        'FRANKENPHP_*', 'CADDY_*',
        // The JVM and its build tools.
        'JAVA_TOOL_OPTIONS', 'JDK_JAVA_OPTIONS', '_JAVA_OPTIONS', 'JAVA_OPTS', 'JAVA_HOME', 'CLASSPATH', 'CATALINA_OPTS',
        'MAVEN_OPTS', 'MAVEN_ARGS', 'MAVEN_CONFIG', 'GRADLE_OPTS', 'GRADLE_USER_HOME',
        // .NET: startup hooks, extra assemblies, and profilers.
        'DOTNET_STARTUP_HOOKS', 'DOTNET_ADDITIONAL_DEPS', 'DOTNET_SHARED_STORE', 'DOTNET_ROOT', 'CORECLR_*', 'ASPNETCORE_HOSTINGSTARTUPASSEMBLIES',
        // Go, Rust, and C: compiler wrappers, flags, and module sources.
        'GOFLAGS', 'GOENV', 'GOROOT', 'GOPROXY', 'GOSUMDB', 'GOTOOLCHAIN', 'CGO_*', 'CARGO_*', 'RUSTC', 'RUSTC_WRAPPER', 'RUSTC_WORKSPACE_WRAPPER',
        'RUSTFLAGS', 'RUSTUP_*', 'CC', 'CXX', 'CFLAGS', 'CXXFLAGS', 'LDFLAGS', 'MAKEFLAGS', 'MAKEFILES',
        // Erlang, Elixir, and Lua.
        'ERL_FLAGS', 'ERL_AFLAGS', 'ERL_ZFLAGS', 'ERL_LIBS', 'ELIXIR_ERL_OPTIONS', 'RELEASE_VM_ARGS', 'MIX_HOME', 'MIX_EXS', 'MIX_ARCHIVES', 'HEX_HOME', 'LUA_INIT*', 'LUA_PATH*', 'LUA_CPATH*',
        // Git: commands it runs and configuration that names more of them.
        'GIT_SSH', 'GIT_SSH_COMMAND', 'GIT_EXEC_PATH', 'GIT_ASKPASS', 'GIT_EXTERNAL_DIFF', 'GIT_PROXY_COMMAND', 'GIT_TEMPLATE_DIR', 'GIT_CONFIG*',
    ];

    public static function matches(string $key): bool
    {
        return Str::is(self::PATTERNS, $key);
    }

    /**
     * Refuses the write when `$actor` acts through a personal access token.
     *
     * @throws TokenVariableReservedException
     */
    public static function ensureWritable(User $actor, string $key): void
    {
        if ($actor->actsThroughAccessToken() && self::matches($key)) {
            throw new TokenVariableReservedException($key);
        }
    }
}
