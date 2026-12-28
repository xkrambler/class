<?php

/*

	Light Class to create WebSocket Servers based on RFC6455 and KISS principle v0.2
	(c)2017 by Pablo Rodríguez Rey (https://mr.xkr.es/)
	Distributed under the GPL version 3 license (http://www.gnu.org/licenses/gpl-3.0.html)

	Example usage:

		$ws=new \x\WebSocketServer([
			"port"=>52303, // TCP port (required)
			//"protocol"=>"example_proto",
			"onconnect"=>function($ws, $client, $ip){
				echo $ip.":".$client." connect\n";
			},
			"onready"=>function($ws, $client, $ip, $headers){
				echo $ip.":".$client." ready\n";
			},
			"onclose"=>function($ws, $client, $ip){
				echo $ip.":".$client." close\n";
			},
			"onsend"=>function($ws, $client, $ip, $raw, $sent){
				echo $ip.":".$client." send raw(".$sent.")=".$raw."\n";
			},
			"onrecv"=>function($ws, $client, $ip, $raw){
				echo $ip.":".$client." recv raw(".strlen($raw).")=".$raw."\n";
				if ($data == "TEST") $ws->send($client, "TESTED!");
			},
			"ondata"=>function($ws, $client, $ip, $data, $raw){
				if ($data["ping"]) $ws->data($client, ["pong"=>$data["ping"]]);
			},
			"onstatuscode"=>function($ws, $client, $ip, $statuscode, $statuscodetext){
				echo $ip.":".$client." statuscode: statuscode=".$statuscode.($statuscodetext?":".$statuscodetext:"")."\n";
			},
			"onopcode"=>function($ws, $client, $ip, $opcode, $raw){
				echo $ip.":".$client." opcode: opcode=".$opcode." raw(".strlen($raw).")=".$raw."\n";
			},
		]);

		// start server and create main loop
		if ($ws->start()) {
			echo "started\n";
			$ws->loop();
		}
		echo "An error has ocurred and websocket server did not started.\n";
		exit(1);

*/

namespace x;

class WebSocketServer {

	public $socket=false;
	public $clients=[];
	public $headers=[];
	public $statuscodes=[
		1000=>"Normal Closure",
		1001=>"Going Away",
		1002=>"Protocol error",
		1003=>"Unsupported Data",
		1004=>"-Reserved-",
		1005=>"No Status Rcvd",
		1006=>"Abnormal Closure",
		1007=>"Invalid frame payload data",
		1008=>"Policy Violation",
		1009=>"Message Too Big",
		1010=>"Mandatory Ext.",
		1011=>"Internal Server Error",
		1015=>"TLS handshake",
	];
	protected $o=[];
	protected $ncid=0;

	// constructor
	function __construct($o=[]) {
		$this->set($o);
		//register_shutdown_function([$this, '__destruct']);
	}

	// destructor
	function __destruct() {
		$this->stop();
	}

	// get/set/isset setup configuration
	function __get($n) { return $this->o[$n]; }
	function __set($n, $v) { $this->o[$n]=$v; }
	function __isset($n) { return isset($this->o[$n]); }

	// initialize setup and parse values
	function set($o=[]) {
		if (($o["loopdelay"]  ?? 0) < 1) $o["loopdelay"] =10000; // 10ms
		if (($o["headersize"] ?? 0) < 1) $o["headersize"]=1024*64; // 64KB
		if (($o["buffersize"] ?? 0) < 1) $o["buffersize"]=1024*4; // 4KB
		if (($o["packetsize"] ?? 0) < 1) $o["packetsize"]=4*1024*1024+1024; // 4MB+1KB
		$this->o=$o;
	}

	// create main loop (will never end)
	function loop() {
		while (true) {
			if ($this->iterate()) {
				if (($event=$this->oniterate) && is_callable($event)) $event($this);
			} else {
				$r=null;
				if (($event=$this->onloop) && is_callable($event)) $r=$event($this);
				if ($r === null || $r === false) usleep($this->loopdelay); // delay to prevent active waiting and waste CPU
			}
		}
	}

	// start server
	function start() {
		$e=error_reporting();
		error_reporting(0);
		// create TCP/IP sream socket
		if (!$this->socket=socket_create(AF_INET, SOCK_STREAM, SOL_TCP)) {
			error_reporting($e);
			return $this->errorSocket();
		}
		// reuseable port
		if (!socket_set_option($this->socket, SOL_SOCKET, SO_REUSEADDR, 1)) {
			error_reporting($e);
			return $this->errorSocket($this->socket);
		}
		// bind socket to specified address and port (0.0.0.0 by default)
		$host=($this->host ?: "0.0.0.0");
		if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			error_reporting($e);
			return $this->error("Invalid bind address: ".$host);
		}
		if (!(@socket_bind($this->socket, $host, $this->port))) {
			error_reporting($e);
			return $this->errorSocket($this->socket);
		}
		// listen to port
		if (!socket_listen($this->socket)) {
			error_reporting($e);
			return $this->errorSocket($this->socket);
		}
		// create & add listening socket to the list
		$this->clients=[$this->socket];
		// on start event
		if ($event=$this->onstart) $event($this, $this->socket);
		// all OK
		return true;
	}

	// close listening socket
	function stop() {
		if ($this->socket) {
			socket_close($this->socket);
			$this->socket=false;
		}
	}

	// close client socket and remove from client list
	function close($client){
		if ($socket=$this->clients[$client]) {
			$ip="";
			@socket_getpeername($socket, $ip);
			socket_close($socket);
			if ($event=$this->onclose) $event($this, $client, $ip);
			unset($this->clients[$client]);
		}
	}

	// mask outgoing message
	function mask($data) {
		$b1=0x80 | (0x1 & 0x0f);
		$len=strlen((string)($data ?? ""));
		if ($len < 126) $header=pack('CC', $b1, $len);
		elseif ($len >= 126 && $len <= 65535) $header=pack('CCn', $b1, 126, $len);
		else $header=pack('CCJ', $b1, 127, $len); // if ($len > 65535)
		return $header.$data;
	}

	// unmask incoming framed message
	function unmask($packet) {

		// if packet does not contain opcode or length, not completed
		if (strlen((string)($packet ?? "")) < 2) return false;

		// decode using RFC
		$opcode=ord($packet[0]) & 0x0F;
		$len=ord($packet[1]) & 127;
		if ($len == 126) {
			$masks=substr((string)($packet ?? ""), 4, 4);
			$len=(ord($packet[2]) << 8)+ord($packet[3]);
			$payload=substr((string)($packet ?? ""), 8, $len);
			$packet=substr((string)($packet ?? ""), 8+$len);
		} elseif ($len == 127) {
			$masks=substr((string)($packet ?? ""), 10, 4);
			$len=
				(ord($packet[2]) << 56) + (ord($packet[3]) << 48) +
				(ord($packet[4]) << 40) + (ord($packet[5]) << 32) +
				(ord($packet[6]) << 24) + (ord($packet[7]) << 16) +
				(ord($packet[8]) <<  8) +  ord($packet[9])
			;
			$payload=substr((string)($packet ?? ""), 14, $len);
			$packet=substr((string)($packet ?? ""), 14+$len);
		} else {
			$masks=substr((string)($packet ?? ""), 2, 4);
			$payload=substr((string)($packet ?? ""), 6, $len);
			$packet=substr((string)($packet ?? ""), 6+$len);
		}

		// incomplete messages, do not unmask
		if (strlen((string)($payload ?? "")) < $len) return false;

		// unmask
		$data="";
		for ($i=0; $i < strlen((string)($payload ?? "")); ++$i)
			$data.=$payload[$i]^$masks[$i%4];

		// return unmasked opcode, data, length and return next packet
		return [
			"opcode"=>$opcode,
			"data"  =>$data,
			"len"   =>$len,
			"packet"=>$packet,
		];

	}

	// send data JSON-encoded to all connected clients
	function dataAll($data) {
		return $this->sendAll(json_encode($data));
	}

	// send data JSON-encoded to one client
	function data($client, $data) {
		return $this->send($client, json_encode($data));
	}

	// send message to all clients
	function sendAll($msg) {
		if ($this->clients)
			foreach ($this->clients as $client=>$socket)
				if ($client)
					$this->send($client, $msg);
		return true;
	}

	// send string to one client
	function send($client, $msg) {
		if ($socket=$this->clients[$client]) {
			$data=$this->mask($msg);
			$sent=socket_write($socket, $data, strlen((string)($data ?? "")));
			if ($event=$this->onsend) {
				@socket_getpeername($socket, $ip);
				$event($this, $client, $ip, $msg, $sent);
			}
			return $sent;
		}
		return null;
	}

	// handshake for new client
	function handshaking($socket, $header) {

		// reset headers
		$this->headers=[];
		$lines=preg_split("/\r\n/", (string)($header ?? ""));

		// obtain method, url and http protocol
		list($this->method, $this->url, $this->http)=explode(" ", (string)($lines[0] ?? ""));

		// parse headers
		foreach ($lines as $line) {
			$line=chop((string)($line ?? ""));
			if (preg_match('/\A(\S+): (.*)\z/', (string)($line ?? ""), $matches))
				$this->headers[($matches[1] ?? "")]=$matches[2];
		}
		$sec_key=$this->headers['Sec-WebSocket-Key'];
		$sec_accept=base64_encode(pack('H*', sha1($sec_key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11')));

		// handshaking header
		$upgrade=""
			."HTTP/1.1 101 Web Socket Protocol Handshake\r\n"
			."Upgrade: websocket\r\n"
			."Connection: Upgrade\r\n"
			.($this->host?"WebSocket-Origin: ".$this->host."\r\n":"")
			//."WebSocket-Location: ws://".$this->host.":".$this->port."/test/\r\n"
			.($this->protocol?"Sec-WebSocket-Protocol: ".$this->protocol."\r\n":"")
			."Sec-WebSocket-Accept: ".$sec_accept."\r\n"
			."\r\n"
		;
		socket_write($socket, $upgrade, strlen((string)($upgrade ?? "")));

	}

	// iterate
	function iterate() {

		// repeat until no changes found
		$iterations=0;
		do {

			// initial client list
			if (!($changed=$this->clients)) return;

			// returns the changed socket resources in $changed array
			$null=null;
			socket_select($changed, $null, $null, 0, 10);

			// check for new socket
			if (in_array($this->socket, $changed)) {

				// accept new socket and add to our client list
				$socket_new=socket_accept($this->socket);

				// add socket to our clients
				$client=++$this->ncid;
				$this->clients[$client]=$socket_new;

				// get remote IP address
				@socket_getpeername($socket_new, $ip);

				// make room for new socket
				$found_socket=array_search($this->socket, $changed);
				unset($changed[$found_socket]);

				// connection event
				if ($event=$this->onconnect) $event($this, $client, $ip);

				// read header
				$buf=@socket_read($socket_new, $this->headersize);
				if ($p=strpos((string)($buf ?? ""), "\r\n\r\n")) {
					// perform websocket handshake
					$this->handshaking($socket_new, substr((string)($buf ?? ""), 0, $p+4));
					$buf=substr((string)($buf ?? ""), $p+4);
					// connection event
					if ($event=$this->onready) $event($this, $client, $ip, $this->headers);
				} else {
					$this->close($client);
				}

			}

			// loop through all sockets with new activity
			if ($changed) foreach ($changed as $socket) {

				// get client index
				$client=array_search($socket, $this->clients);

				// get remote IP address
				if (@socket_getpeername($socket, $ip)) {

					// check for any incomming data
					$packet="";
					while (socket_recv($socket, $buf, $this->buffersize, 0) > 0) {

						// add to packet buffer
						$packet.=$buf;

						// check packet size limit
						if (strlen((string)($packet ?? "")) < $this->packetsize) {

							// unmask data, if false, packet is not complete, continue receiving
							while ($info=$this->unmask($packet)) {
								//echo $info["len"]."/".strlen($packet)."/".strlen($info["packet"]);

								// copy next buffer
								$packet=$info["packet"];

								// check opcodes
								if (
									   $info["opcode"] == 1 // text
									|| $info["opcode"] == 2 // binary
								) {

									// call recv/data events (RAW/JSON)
									if ($event=$this->onrecv) $event($this, $client, $ip, $info["data"]);
									if ($event=$this->ondata) $event($this, $client, $ip, json_decode((string)($info["data"] ?? ""), true), $info["data"]);

								} else {

									// opcodes events
									if (strlen((string)($info["data"] ?? "")) == 2) {
										$statuscode=(ord($info["data"][0])*256+ord($info["data"][1]));
										if ($event=$this->onstatuscode) $event($this, $client, $ip, $info["opcode"], $statuscode, $this->statuscodes[$statuscode]);
									} else {
										if ($event=$this->onopcode) $event($this, $client, $ip, $info["opcode"], $info["data"]);
									}

									// unknown opcodes cause disconnection
									$this->close($client);

								}
							}

							// exit this loop
							if (!strlen((string)($packet ?? ""))) break 2;

						} else {

							// reset packet
							$packet="";

						}

					}

					// check read error sockets
					$buf=@socket_read($socket, $this->buffersize, PHP_NORMAL_READ);
					if ($buf === false) $this->close($client);

				} else {

					// disconnect if error on socket_getpeername
					$this->close($client);

				}

				// record iterations
				$iterations++;

			}

		// while we have any change, iterate again
		} while ($changed);

		// returns the number of active iterations
		return $iterations;

	}

	// derived key for WebSocket tokens
	static function tokenKey($o=[]) {
		$salt=(string)($o["salt"] ?? "");
		$key=(string)($o["key"] ?? "");
		if ($salt === "" || $key === "") return false;
		return hash_hmac("sha256", $salt, $key, true);
	}

	// base64url encoding without padding
	static function base64UrlEncode($data) {
		return rtrim(strtr(base64_encode((string)$data), "+/", "-_"), "=");
	}

	// strict base64url decoding
	static function base64UrlDecode($data) {
		if (!is_string($data) || $data === "" || !preg_match('/^[A-Za-z0-9_-]+$/', $data)) return false;
		$pad=strlen($data)%4;
		if ($pad) $data.=str_repeat("=", 4-$pad);
		return base64_decode(strtr($data, "-_", "+/"), true);
	}

	// signed token to authenticate the WebSocket (HMAC SHA-256 with expiration)
	static function token($o=[]) {
		$uid=intval($o["uid"] ?? 0);
		if ($uid < 1) return "";
		if (!($key=self::tokenKey($o))) return "";
		$now=time();
		$payload=self::base64UrlEncode(json_encode([
			"uid"=>$uid,
			"iat"=>$now,
			"exp"=>$now+max(1, intval($o["ttl"] ?? 3600)),
		]));
		$sig=self::base64UrlEncode(hash_hmac("sha256", $payload, $key, true));
		return $payload.".".$sig;
	}

	// verify WebSocket token and return its data
	static function tokenVerify($o=[]) {
		$token=(string)($o["token"] ?? "");
		if ($token === "" || strlen($token) > 2048) return false;
		if (!($key=self::tokenKey($o))) return false;
		$parts=explode(".", $token);
		if (count($parts) !== 2) return false;
		list($payload, $sig)=$parts;
		$rawSig=self::base64UrlDecode($sig);
		if ($rawSig === false) return false;
		$expected=hash_hmac("sha256", $payload, $key, true);
		if (!hash_equals($expected, $rawSig)) return false;
		$raw=self::base64UrlDecode($payload);
		if ($raw === false) return false;
		$data=json_decode($raw, true);
		if (!is_array($data)) return false;
		$uid=intval($data["uid"] ?? 0);
		$iat=intval($data["iat"] ?? 0);
		$exp=intval($data["exp"] ?? 0);
		$now=time();
		if ($uid < 1 || $iat < 1 || $iat > $now+60 || $exp <= $now) return false;
		return ["uid"=>$uid, "iat"=>$iat, "exp"=>$exp];
	}

	// set socket error
	function errorSocket($socket=null) {
		$n=socket_last_error($socket);
		return $this->error("Error #".$n.": ".socket_strerror($n));
	}

	// get/set last error
	function error($error=null) {
		if ($error !== null) {
			$this->error=$error;
			return false;
		}
		return $this->error;
	}

	// dump error
	function err($doexit=1) {
		perror($this->error, $doexit);
	}

	// return as string
	function __toString() {
		return __CLASS__;
	}

}
