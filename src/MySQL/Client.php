<?php declare(strict_types=1);
/**
 * Copyright © 2024 cclilshy
 * Email: jingnigg@gmail.com
 *
 * This software is licensed under the MIT License.
 * For full license details, please visit: https://opensource.org/licenses/MIT
 *
 * By using this software, you agree to the terms of the license.
 * Contributions, suggestions, and feedback are always welcome!
 */

namespace Ripple\Database\MySQL;

use Closure;
use InvalidArgumentException;
use PDO;
use Ripple\Database\Config;
use Ripple\Database\Interface\ClientInterface;
use Ripple\Database\Interface\StatementInterface;
use Ripple\Database\MySQL\Constant\Capabilities;
use Ripple\Database\MySQL\Constant\Charset;
use Ripple\Database\MySQL\Constant\Protocol;
use Ripple\Database\Interface\BufferInterface;
use Ripple\Database\MySQL\Data\Buffer\Text;
use Ripple\Database\MySQL\Data\Buffer\Statement;
use Ripple\Database\MySQL\Data\ResultSet;
use Ripple\Database\MySQL\Exception\MySQLException;
use Ripple\Database\MySQL\Protocol\Message\EofPacket;
use Ripple\Database\MySQL\Protocol\Message\ErrPacket;
use Ripple\Database\MySQL\Protocol\Message\Message;
use Ripple\Database\MySQL\Protocol\Message\OkPacket;
use Ripple\Database\MySQL\Protocol\Message\StatementOkPacket;
use Ripple\Database\MySQL\Protocol\Coder\Decode;
use Ripple\Database\MySQL\Protocol\Coder\Encode;
use Ripple\Database\MySQL\Protocol\Encrypt;
use Ripple\Database\MySQL\Exception\ConnectionException;
use Ripple\Sync\Mutex;
use Throwable;
use Ripple\Runtime\Exception\RuntimeException;

use function ceil;
use function intval;
use function is_array;
use function max;
use function openssl_get_publickey;
use function openssl_public_encrypt;
use function str_repeat;
use function strlen;
use function substr;
use function gettype;
use function is_string;
use function get_class;

use const OPENSSL_PKCS1_OAEP_PADDING;

/**
 * @property-read int $lastErrCode
 * @property-read string $lastErrMsg
 * @property-read string $lastErrState
 */
class Client implements ClientInterface
{
    // 等待握手
    public const STEP_HANDSHAKE = 0;

    // 握手响应
    public const STEP_FAST_PATH = 2;

    // 连接已建立
    public const STEP_ESTABLISHED = 5;

    public const COM_QUERY = "\x03";
    public const COM_STMT_PREPARE = "\x16";
    public const COM_STMT_EXECUTE = "\x17";
    public const COM_PING = "\x0e";

    /**
     * 当前连接步骤
     * @var int
     */
    protected int $step = Client::STEP_HANDSHAKE;

    /**
     * MySQL协议版本
     * @var int
     */
    protected int $protocol;

    /**
     * MySQL服务器版本
     * @var string
     */
    protected string $version;

    /**
     * 服务器线程
     * @var int
     */
    protected int $threadId;

    /**
     * 认证插件数据
     * @var string
     */
    protected string $authPluginData;

    /**
     * 服务器能力标志
     * @var int
     */
    protected int $serverCapabilities;

    /**
     * 服务器字符集
     * @var Charset
     */
    protected Charset $charset;

    /**
     * 服务器状态标志
     * @var int
     */
    protected int $serverStatus;

    /**
     * 服务器扩展能力标志
     * @var int
     */
    protected int $serverCapabilitiesExtension;

    /**
     * 认证插件名称
     * @var ?string
     */
    protected ?string $authPluginName = null;

    /**
     * 握手完成标志
     * @var bool
     */
    protected bool $handshake = false;

    /**
     * 连接配置
     * @var Config
     */
    protected Config $config;

    /**
     * 连接超时时间（秒）
     * @var int
     */
    protected int $timeout = 0;

    /**
     * 客户端字符集
     * @var Charset
     */
    protected Charset $clientCharset;

    /**
     * 事务嵌套深度
     */
    protected int $txDepth = 0;

    /**
     * @var int|null
     */
    protected ?int $lastErrCode = null;

    /**
     * @var string|null
     */
    protected ?string $lastErrMsg = null;

    /**
     * @var string|null
     */
    protected ?string $lastErrState = null;

    /**
     * @var Connection
     */
    public Connection $connection;

    /**
     * 构造函数
     * @param Config|array|string $config 连接配置
     * @param string|null $username 用户名
     * @param string|null $password 密码
     * @param ?array $options 额外选项
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function __construct(
        Config|array|string $config,
        ?string             $username = null,
        ?string             $password = null,
        array|null          $options = []
    ) {
        $this->initConfig($config, $username, $password, $options);
        $this->connection = new Connection("tcp://{$this->config->host}:{$this->config->port}");
        $this->connect();
        $this->mutex = new Mutex();
    }

    /**
     *
     */
    public function __destruct()
    {
        $this->close();
    }

    /**
     * 连接到 MySQL 服务器
     * @return void
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function connect(): void
    {
        if ($this->handshake) {
            return;
        }

        if ($this->step !== Client::STEP_HANDSHAKE) {
            throw new RuntimeException("Connection already established.");
        }

        try {
            $this->connection->resetSequenceId();
            $_ = $this->connection->waitPayload();
            $handshakePacket = Message::decodeOrContent($_);
        } catch (Throwable $e) {
            $this->mysqlException($e);
        }

        if (!is_string($handshakePacket)) {
            throw new RuntimeException("Expected handshake packet, got: " . gettype($handshakePacket));
        }

        $this->initServerInfo($handshakePacket);
        $this->respondHandshake();

        do {
            // 验证结果与服务器要求切换认证方式
            try {
                $_ = $this->connection->waitPayload();
                $authResponse = Message::decodeOrContent($_);
            } catch (Throwable $e) {
                $this->mysqlException($e);
            }

            if ($authResponse instanceof OkPacket) {
                break;
            }

            if ($authResponse instanceof EofPacket) {
                break;
            }

            if ($authResponse instanceof ErrPacket) {
                throw new MySQLException($authResponse);
            }

            if ($authResponse[0] === "\x01") {
                $extra = substr($authResponse, 1);
                $extra = Decode::RestOfPacketString($extra);
                if (empty($extra)) {
                    throw new RuntimeException("Invalid auth switch request.");
                }

                if ($extra[0] === "\x03") {
                    // fast auth success; do not send anything; wait for OK
                    continue;
                }

                if ($extra[0] === "\x04") {
                    // full auth required; request public key
                    $this->connection->send("\x02");
                    continue;
                }

                if ($extra[0] === "\x2d") {
                    $publicKey = openssl_get_publickey($extra);
                    if ($publicKey === false) {
                        throw new RuntimeException("Invalid public key.");
                    }

                    $password = "{$this->config->password}\0";
                    $authDataLength = strlen($this->authPluginData);
                    $passwordLength = strlen($this->config->password);
                    $repeatCount = intval(ceil($passwordLength / $authDataLength));
                    $repeatedAuthPluginData = str_repeat($this->authPluginData, $repeatCount);
                    $isEncrypted = openssl_public_encrypt(
                        $password ^ $repeatedAuthPluginData,
                        $result,
                        $publicKey,
                        OPENSSL_PKCS1_OAEP_PADDING
                    );

                    if (!$isEncrypted) {
                        throw new RuntimeException("Failed to encrypt password.");
                    }

                    $this->connection->send($result);
                }
            } else {
                // 标签 (1 byte)
                $tag = Decode::FixedLengthInteger($authResponse, 1);

                // 认证插件名称 (null-terminated string)
                $this->authPluginName = Decode::NullTerminatedString($authResponse);

                // 认证插件数据 (剩余部分)
                $this->authPluginData = Decode::RestOfPacketString($authResponse);
                $this->sendAuthSwitchResponse();
            }
        } while (1);

        $this->step = Client::STEP_ESTABLISHED;
        $this->handshake = true;
        $this->connection->resetSequenceId();
    }

    /**
     * COM_PING
     * @return bool
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function ping(): bool
    {
        $this->connection->resetSequenceId();
        try {
            $this->connection->send(self::COM_PING);

            $_ = $this->connection->waitPayload();
            $resp = Message::decodeOrContent($_);

            if ($resp instanceof OkPacket || $resp instanceof EofPacket) {
                return true;
            }

            if ($resp instanceof ErrPacket) {
                throw new MySQLException($resp);
            }

            $pkt = Message::decodeOrContent($resp);
            return $pkt instanceof OkPacket || $pkt instanceof EofPacket;
        } catch (Throwable $e) {
            $this->mysqlException($e);
        }
    }

    /**
     * 执行SQL查询
     * @param string $sql
     * @param array $params
     * @return ResultSet 查询结果集
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function query(string $sql, array $params = []): ResultSet
    {
        try {
            return $this->request(self::COM_QUERY, $sql, new Text($sql, $this));
        } catch (Throwable $e) {
            $this->mysqlException($e);
        }
    }

    /**
     * 准备预处理语句
     * @param string $sql SQL查询语句
     * @return StatementInterface 预处理语句对象
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function prepare(string $sql): StatementInterface
    {
        try {
            return new Statement($sql, $this);
        } catch (Throwable $e) {
            $this->mysqlException($e);
        }
    }

    /**
     * 开始事务
     * @return void
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function beginTransaction(): void
    {
        try {
            if ($this->txDepth === 0) {
                $this->query("START TRANSACTION;");
            }

            $this->txDepth++;
        } catch (MySQLException $exception) {
            throw $exception;
        } catch (Throwable $e) {
            $this->mysqlException($e);
        }
    }

    /**
     * 执行事务
     * @param Closure $callback 要在事务中执行的闭包函数
     * @return void
     * @throws ConnectionException
     * @throws MySQLException
     * @throws Throwable
     */
    public function transaction(Closure $callback): void
    {
        $this->beginTransaction();
        try {
            $callback();
            $this->commit();
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * 提交事务
     * @return void
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function commit(): void
    {
        if ($this->txDepth <= 0) {
            return;
        }

        try {
            if ($this->txDepth === 1) {
                try {
                    $this->query("COMMIT;");
                } catch (Throwable $e) {
                    $this->mysqlException($e);
                }
            }
        } finally {
            $this->txDepth--;
        }
    }

    /**
     * 回滚事务
     * @return void
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function rollback(): void
    {
        if ($this->txDepth <= 0) {
            return;
        }

        try {
            // 仅最外层回滚时发送 ROLLBACK
            if ($this->txDepth === 1) {
                try {
                    $this->query("ROLLBACK;");
                } catch (Throwable $e) {
                    $this->mysqlException($e);
                }
            }
        } finally {
            $this->txDepth--;
        }
    }

    /**
     * @return void
     */
    public function disconnect(): void
    {
        return;
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->handshake;
    }

    /**
     * 是否正在事务中
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->txDepth > 0;
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'lastErrCode' => $this->lastErrCode,
            'lastErrMsg' => $this->lastErrMsg,
            'lastErrState' => $this->lastErrState,
            default => throw new InvalidArgumentException("Unknown property $name"),
        };
    }

    /**
     * @param mixed $config
     * @param string|null $username
     * @param string|null $password
     * @param array|null $options
     * @return void
     */
    protected function initConfig(mixed $config, ?string $username = null, ?string $password = null, array|null $options = []): void
    {
        if ($config instanceof Config) {
            $this->config = $config;
        } elseif (is_array($config)) {
            $this->config = Config::fromArray($config);
        } elseif (!$username || !$password) {
            throw new InvalidArgumentException("Username and password are required.");
        } else {
            $this->config = Config::formString($config, $username, $password);
        }

        if ($charset = $this->config->charset ?? $options['charset'] ?? null) {
            $this->clientCharset = Charset::fromString($charset);
        } else {
            $this->clientCharset = Charset::UTF8;
        }
        if (isset($options['timeout'])) {
            $this->timeout = intval($options['timeout']);
        } elseif (isset($options[PDO::ATTR_TIMEOUT])) {
            $this->timeout = intval($options[PDO::ATTR_TIMEOUT]);
        }
    }

    /**
     * 关闭连接
     * 关闭与 MySQL 服务器的网络连接
     * @return void
     */
    public function close(): void
    {
        $this->connection->close();
    }

    /**
     *          _oo0oo_
     *         o8888888o
     *         88" . "88
     *         (| -_- |)
     *         0\  =  /0
     *       ___/`---'\___
     *     .' \\|     |// '.
     *    / \\|||  :  |||// \
     *   / _||||| -:- |||||_ \
     *  |   | \\\  -  /// |   |
     *  | \_|  ''\---/''  |_/ |
     *  \  .-\__  '-'  ___/-. /
     * 处理握手包
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_connection_phase_packets_protocol_handshake_v10.html
     * @param string $content 握手包内容
     * @param Protocol $version 协议版本
     * @return void
     */
    protected function initServerInfo(string $content, Protocol $version = Protocol::HandshakeV10): void
    {
        if ($version !== Protocol::HandshakeV10) {
            throw new RuntimeException("Unsupported protocol version: {$version->value}");
        }

        // 使用引用传递来解析握手包
        $tempContent = $content;

        // 协议版本 (1 byte)
        $this->protocol = Decode::FixedLengthInteger($tempContent, 1);

        // 服务器版本 (null-terminated string)
        $this->version = Decode::NullTerminatedString($tempContent);

        // 线程ID (4 bytes)
        $this->threadId = Decode::FixedLengthInteger($tempContent, 4);

        // 认证插件数据第一部分 (8 bytes)
        $this->authPluginData = Decode::FixedLengthString($tempContent, 8);

        // 忽略填充字节 (1 byte)
        Decode::FixedLengthInteger($tempContent, 1);

        // 服务器能力标志 (2 bytes)
        $this->serverCapabilities = Decode::FixedLengthInteger($tempContent, 2);

        // 字符集 (1 byte)
        $charset = Decode::FixedLengthInteger($tempContent, 1);

        if (!isset($this->clientCharset)) {
            if (!($charset & $this->clientCharset->value)) {
                throw new RuntimeException("Unsupported charset: {$charset}");
            }
        }

        // 服务器状态 (2 bytes)
        $this->serverStatus = Decode::FixedLengthInteger($tempContent, 2);

        // 服务器扩展能力标志 (2 bytes)
        $this->serverCapabilitiesExtension = Decode::FixedLengthInteger($tempContent, 2);

        // 组合完整的能力标志
        $this->serverCapabilities = ($this->serverCapabilitiesExtension << 16) | $this->serverCapabilities;

        // 认证插件数据长度 (1 byte)
        $authPluginData2Length = 0;
        if ($this->serverCapabilities & Capabilities::CLIENT_PLUGIN_AUTH->value) {
            $authPluginData2Length = Decode::FixedLengthInteger($tempContent, 1);
        } else {
            // 忽略填充字节
            Decode::FixedLengthInteger($tempContent, 1);
        }

        // 忽略保留字段 (10 bytes)
        Decode::FixedLengthString($tempContent, 10);

        // 认证插件数据第二部分
        $authPluginData2Length = max(13, $authPluginData2Length - 8);
        $authPluginData2 = Decode::FixedLengthString($tempContent, $authPluginData2Length);
        $this->authPluginData .= $authPluginData2;

        // 认证插件名称
        if ($this->serverCapabilities & Capabilities::CLIENT_PLUGIN_AUTH->value) {
            $this->authPluginName = Decode::NullTerminatedString($tempContent);
        } else {
            // 忽略认证插件名称
            Decode::NullTerminatedString($tempContent);
        }
    }

    /**
     * 发送握手响应
     * 向服务器发送握手响应包, 包含认证信息
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_connection_phase_packets_protocol_handshake_response.html
     * @param Protocol $version 协议版本
     * @return void
     * @throws ConnectionException
     */
    protected function respondHandshake(Protocol $version = Protocol::HandshakeResponse41): void
    {
        if ($version !== Protocol::HandshakeResponse41) {
            throw new RuntimeException("Unsupported protocol version: {$version->value}");
        }

        $packet = [];
        $packet[] = Encode::FixedLengthInteger(Client::capabilities(), 4);

        // $maxPacketSize
        $packet[] = Encode::FixedLengthInteger(0x40000000, 4);

        // $charset
        $packet[] = Encode::FixedLengthInteger($this->clientCharset->value, 1);

        // $unused
        $packet[] = str_repeat("\0", 23);

        // $username
        $packet[] = Encode::NullTerminatedString($this->config->user);

        // $authData
        if (Client::capabilities() & Capabilities::CLIENT_PLUGIN_AUTH_LENENC_CLIENT_DATA->value) {
            $packet[] = Encode::LengthEncodedString($this->generateAuthData($this->config->password));
        } else {
            // $authResponseLength
            $packet[] = Encode::FixedLengthInteger(
                strlen($authData = $this->generateAuthData($this->config->password)),
                1
            );
            $packet[] = $authData;
        }

        // $database
        if (Client::capabilities() & Capabilities::CLIENT_CONNECT_WITH_DB->value) {
            $packet[] = Encode::NullTerminatedString($this->config->database);
        }

        // $pluginName
        if (Client::capabilities() & Capabilities::CLIENT_PLUGIN_AUTH->value) {
            $packet[] = Encode::NullTerminatedString($this->authPluginName);
        }

        if (Client::capabilities() & Capabilities::CLIENT_CONNECT_ATTRS->value) {
            // 连接时发送发送自定义的 key-value 属性
        }

        if (Client::capabilities() & Capabilities::CLIENT_ZSTD_COMPRESSION_ALGORITHM->value) {
            // ZSTD压缩
        }

        $this->connection->send($packet);
    }

    /**
     * @return int
     */
    public static function capabilities(): int
    {
        return Capabilities::CLIENT_PROTOCOL_41->value |
            Capabilities::CLIENT_PLUGIN_AUTH->value |
            Capabilities::CLIENT_CONNECT_WITH_DB->value |
            Capabilities::CLIENT_PLUGIN_AUTH_LENENC_CLIENT_DATA->value |
            Capabilities::CLIENT_TRANSACTIONS->value |
            Capabilities::CLIENT_RESERVED2->value |
            Capabilities::CLIENT_DEPRECATE_EOF->value;
        // | Capabilities::CLIENT_OPTIONAL_RESULTSET_METADATA->value;
    }

    /**
     * 生成认证数据
     * @param string $password 原始密码
     * @return string 认证数据
     */
    protected function generateAuthData(string $password): string
    {
        if ($this->serverCapabilities & Capabilities::CLIENT_PLUGIN_AUTH->value) {
            return match ($this->authPluginName) {
                'mysql_native_password' => Encrypt::nativePassword($password, $this->authPluginData),
                'caching_sha2_password' => Encrypt::sha2Password($password, $this->authPluginData),
                'mysql_clear_password' => $password,
                'sha1_password' => Encrypt::sha1Password($password, $this->authPluginData),
                'bcrypt_password' => Encrypt::bcryptPassword($password),
                'argon2_password' => Encrypt::argon2Password($password),
                default => throw new RuntimeException("Unsupported auth method: {$this->authPluginName}")
            };
        }

        return Encrypt::nativePassword($password, $this->authPluginData);
    }

    /**
     * 发送认证切换响应
     * @return void
     * @throws ConnectionException
     */
    protected function sendAuthSwitchResponse(): void
    {
        $this->connection->send($this->generateAuthData($this->config->password));
    }

    /**
     * @var Mutex
     */
    private Mutex $mutex;

    /**
     * 一次完整请求流程
     * @param string $command
     * @param string $query 要发送的数据包
     * @param ?BufferInterface $heap 数据堆, 用于存储响应结果
     * @return ?ResultSet 服务器响应结果
     * @throws ConnectionException
     * @throws MySQLException
     */
    public function request(string $command, string $query, ?BufferInterface $heap = null): ?ResultSet
    {
        try {
            // 获得唯一所
            $this->mutex->lock();

            // 开始新的命令序列
            $this->connection->resetSequenceId();

            // 发送数据包
            $this->connection->send("{$command}{$query}");

            while ($heap) {
                try {
                    $payload = $this->connection->waitPayload();
                } catch (Throwable $e) {
                    $this->mysqlException($e);
                }

                if ($command === self::COM_STMT_EXECUTE) {
                    $heap->filling($payload);
                } else {
                    $packet = Message::decodeOrContent($payload, $command === self::COM_STMT_PREPARE);
                    if (is_string($packet)) {
                        $heap->filling($packet);
                    } elseif ($packet instanceof StatementOkPacket && $heap instanceof Statement) {
                        $heap->markStatementOk($packet);
                    } elseif ($packet instanceof OkPacket) {
                        $heap->markOk($packet);
                    } elseif ($packet instanceof ErrPacket) {
                        throw new MySQLException($packet);
                    } elseif ($packet instanceof EofPacket) {
                        $heap->markEof($packet);
                    }
                }

                if ($heap->isComplete()) {
                    break;
                }
            }

            return $heap ? new ResultSet($heap) : null;
        } finally {
            $this->mutex->unlock();
        }
    }

    /**
     * @param mixed $e
     * @return void
     * @throws ConnectionException
     * @throws MySQLException
     */
    protected function mysqlException(mixed $e): void
    {
        $this->lastErrCode = $e->getCode();
        $this->lastErrMsg = $e->getMessage();

        if (get_class($e) === ConnectionException::class) {
            $this->close();
            throw $e;
        } elseif (get_class($e) === MySQLException::class) {
            $this->lastErrState = $e->errPacket->sqlState;
            if (MySQLException::isConnectionFatal($e->getCode())) {
                throw new ConnectionException($e->getMessage(), $e->getCode());
            }
            throw $e;
        }

        throw $e;
    }
}
