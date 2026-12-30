package poller

import (
	"strings"
	"time"

	"github.com/gosnmp/gosnmp"
)

// BuildSNMPClient configures a GoSNMP client for either SNMPv2c or SNMPv3 (noAuthNoPriv / authNoPriv / authPriv).
// Uses MaxRepetitions=10 and Retries=2 so busy core routers (e.g. MikroTik CCR2116) tolerate an occasional late UDP packet.
func BuildSNMPClient(dev DeviceTarget, timeout time.Duration) *gosnmp.GoSNMP {
	return buildSNMPClient(dev, timeout, 2, 10)
}

// BuildSNMPProbeClient configures a lightweight fast-fail SNMP reachability probe client (default 2s timeout, 1 retry => <= 4s).
func BuildSNMPProbeClient(dev DeviceTarget, timeout time.Duration) *gosnmp.GoSNMP {
	if timeout <= 0 {
		timeout = 2 * time.Second
	}
	return buildSNMPClient(dev, timeout, 1, 10)
}

func buildSNMPClient(dev DeviceTarget, timeout time.Duration, retries int, maxRepetitions uint32) *gosnmp.GoSNMP {
	port := dev.SNMPPort
	if port == 0 {
		port = 161
	}
	if timeout <= 0 {
		timeout = 3 * time.Second
	}

	client := &gosnmp.GoSNMP{
		Target:         dev.TargetIP,
		Port:           port,
		Timeout:        timeout,
		Retries:        retries,
		MaxRepetitions: maxRepetitions,
	}

	if strings.EqualFold(dev.SNMPVersion, "v3") {
		client.Version = gosnmp.Version3
		client.SecurityModel = gosnmp.UserSecurityModel
		client.MsgFlags = resolveV3Flags(dev.Credentials)
		client.SecurityParameters = &gosnmp.UsmSecurityParameters{
			UserName:                 dev.Credentials.Username,
			AuthenticationProtocol:   resolveAuthProto(dev.Credentials.AuthProto),
			AuthenticationPassphrase: dev.Credentials.AuthPass,
			PrivacyProtocol:          resolvePrivProto(dev.Credentials.PrivProto),
			PrivacyPassphrase:        dev.Credentials.PrivPass,
		}
		return client
	}

	community := dev.Credentials.Community
	if community == "" {
		community = "public"
	}
	client.Version = gosnmp.Version2c
	client.Community = community
	return client
}

func resolveV3Flags(creds SNMPCreds) gosnmp.SnmpV3MsgFlags {
	switch strings.ToLower(strings.TrimSpace(creds.AuthLevel)) {
	case "noauthnopriv":
		return gosnmp.NoAuthNoPriv
	case "authnopriv":
		return gosnmp.AuthNoPriv
	case "authpriv":
		return gosnmp.AuthPriv
	}

	if creds.PrivPass != "" && creds.AuthPass != "" {
		return gosnmp.AuthPriv
	}
	if creds.AuthPass != "" {
		return gosnmp.AuthNoPriv
	}
	return gosnmp.NoAuthNoPriv
}

func resolveAuthProto(proto string) gosnmp.SnmpV3AuthProtocol {
	switch strings.ToUpper(strings.TrimSpace(proto)) {
	case "MD5":
		return gosnmp.MD5
	case "SHA", "SHA1", "SHA-1":
		return gosnmp.SHA
	case "SHA224", "SHA-224":
		return gosnmp.SHA224
	case "SHA256", "SHA-256":
		return gosnmp.SHA256
	case "SHA384", "SHA-384":
		return gosnmp.SHA384
	case "SHA512", "SHA-512":
		return gosnmp.SHA512
	default:
		return gosnmp.NoAuth
	}
}

func resolvePrivProto(proto string) gosnmp.SnmpV3PrivProtocol {
	switch strings.ToUpper(strings.TrimSpace(proto)) {
	case "DES":
		return gosnmp.DES
	case "AES", "AES128", "AES-128":
		return gosnmp.AES
	case "AES192", "AES-192":
		return gosnmp.AES192
	case "AES256", "AES-256":
		return gosnmp.AES256
	case "AES192C":
		return gosnmp.AES192C
	case "AES256C":
		return gosnmp.AES256C
	default:
		return gosnmp.NoPriv
	}
}
