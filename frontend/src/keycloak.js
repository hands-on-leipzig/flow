import Keycloak from 'keycloak-js'

const keycloak = new Keycloak({
    url: 'https://sso.hands-on-technology.org/',        // Keycloak base URL
    realm: 'master',
    clientId: 'flow',
})

/**
 * Renew the login if it ends within a minute. The timer in main.js does the same, but browsers slow
 * timers down in background tabs. If it fails, the next request reports the problem.
 */
export async function renewLogin() {
    if (!keycloak.authenticated) return
    try {
        if (await keycloak.updateToken(60)) {
            localStorage.setItem('kc_token', keycloak.token)
        }
    } catch (error) {
        console.warn('Login could not be renewed:', error)
    }
}

export default keycloak
