# Funções de download resistentes a queda do serviço de origem, para os scripts dev/tools/fetch-*.sh
# (usar com `source`). O conteúdo é sempre conferido contra o manifesto sha256 depois, então um espelho
# alternativo não afrouxa a verificação.

# fetch_retry <destino> <url> [<url-alternativa>...]
# Tenta cada URL com várias repetições e espera crescente (também em 5xx e falha de conexão) antes de passar à próxima.
fetch_retry() {
	local dest="$1"
	shift
	local url
	for url in "$@"; do
		if curl -fsS --retry 6 --retry-delay 5 --retry-max-time 90 --retry-all-errors --connect-timeout 15 -o "$dest" "$url"; then
			return 0
		fi
		echo "falhou: $url" >&2
	done
	return 1
}

# retry_cmd <comando...>: repete o comando (até 5 vezes, esperando 10 s, 20 s…) até dar certo.
retry_cmd() {
	local n=1
	until "$@"; do
		if [ "$n" -ge 5 ]; then
			return 1
		fi
		sleep $((n * 10))
		n=$((n + 1))
	done
}
