# =============================================================================
# @file make-fixtures.py
# @path api/tests/Fixtures/ip-database/make-fixtures.py
# @project JS web-platform
# @author JS
# @created 2026
# @description Builds the two tiny MMDB test databases of IpNetwork / UpdateIpDatabaseCommand
#   (dbip-asn-lite.mmdb, dbip-country-lite.mmdb) in the DB-IP Lite layout - documentation
#   address ranges only (RFC 5737 / RFC 3849), no real network.
# @note Run only to change them: pip install mmdb-writer netaddr; python3 make-fixtures.py .
# @dependencies mmdb-writer, netaddr (Python, not needed by the tests)
# =============================================================================
import sys
from netaddr import IPSet
from mmdb_writer import MMDBWriter, MmdbU32
out = sys.argv[1]
asn = MMDBWriter(ip_version=6, database_type='DBIP-ASN-Lite (test)', ipv4_compatible=True)
cc = MMDBWriter(ip_version=6, database_type='DBIP-Country-Lite (test)', ipv4_compatible=True)
nets = [
    ('203.0.113.0/24', 64500, 'Example Cloud Hosting Ltd', 'US'),
    ('198.51.100.0/24', 64501, 'Example Telecom a.s.', 'CZ'),
    ('2001:db8::/32', 64502, 'Example Fiber GmbH', 'DE'),
]
for net, number, org, country in nets:
    asn.insert_network(IPSet([net]), {'autonomous_system_number': MmdbU32(number), 'autonomous_system_organization': org})
    cc.insert_network(IPSet([net]), {'country': {'iso_code': country, 'names': {'en': country}}})
asn.to_db_file(out + '/dbip-asn-lite.mmdb')
cc.to_db_file(out + '/dbip-country-lite.mmdb')
