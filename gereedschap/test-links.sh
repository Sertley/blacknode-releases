#!/usr/bin/env bash
# Test links.c met een kaart van zes domeinen:  bash gereedschap/test-links.sh <gebouwd programma>
set -euo pipefail
programma=$(realpath "$1")
cd "$(mktemp -d)"
printf '0\tbe.b\t1\n1\tcom.big\t1\n2\tcom.c\t1\n3\tnl.a\t1\n4\tnl.a-b\t1\n5\torg.x\t1\n' | gzip > v.gz
printf '#kop\n1\t9\t1\t1\tcom.big\t1\n2\t8\t2\t1\tnl.a\t1\n3\t7\t3\t1\torg.x\t1\n4\t6\t4\t1\tbe.b\t1\n' | gzip > r.gz
# c.com krijgt links van b.be, a.nl, big.com en x.org; a.nl van big.com en zichzelf; x.org van big.com en maar één .be (te weinig).
printf '0\t2\n0\t5\n1\t2\n1\t3\n1\t5\n3\t2\n3\t3\n5\t2\n' | gzip > e.gz
mkdir uit
"$programma" v.gz r.gz e.gz uit 2> /dev/null
diff <(zcat uit/*.gz | sort) <(printf 'a.nl\t1\t0 big.com\nc.com\t4\t0 big.com 3 a.nl 5 x.org 6 b.be\n') || { echo 'FOUT  opzoeklijst'; exit 1; }
echo 'ok    opzoeklijst'
head -c -9 e.gz > half.gz
if "$programma" v.gz r.gz half.gz uit 2> /dev/null; then echo 'FOUT  een half bestand hoort te mislukken'; exit 1; fi
echo 'ok    een half bestand wordt geweigerd'
