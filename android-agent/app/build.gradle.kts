import java.net.URI
import java.security.cert.CertificateFactory
import java.security.cert.X509Certificate

import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

fun loadReleaseSigning(): Properties? {
    val envPath = System.getenv("ANDROID_KEYSTORE_PATH")?.takeIf { it.isNotBlank() }
    val envStorePass = System.getenv("ANDROID_KEYSTORE_PASSWORD")?.takeIf { it.isNotBlank() }
    val envAlias = System.getenv("ANDROID_KEY_ALIAS")?.takeIf { it.isNotBlank() }
    val envKeyPass = System.getenv("ANDROID_KEY_PASSWORD")?.takeIf { it.isNotBlank() }
    if (envPath != null && envStorePass != null && envAlias != null && envKeyPass != null) {
        return Properties().apply {
            setProperty("storeFile", envPath)
            setProperty("storePassword", envStorePass)
            setProperty("keyAlias", envAlias)
            setProperty("keyPassword", envKeyPass)
        }
    }
    val candidates = listOfNotNull(
        rootProject.file("keystore.properties").takeIf { it.isFile },
        System.getProperty("user.home")?.let {
            file("$it/.android/release-signing/device-agent-release.properties")
        }?.takeIf { it.isFile }
    )
    val propsFile = candidates.firstOrNull() ?: return null
    return Properties().apply { propsFile.inputStream().use { load(it) } }
}

val releaseSigningProps = loadReleaseSigning()

fun escapeBuildConfigString(value: String): String =
    value.trim().trimEnd('/').replace("\\", "\\\\").replace("\"", "\\\"")

val configuredApplicationId: String = (project.findProperty("RELEASE_APPLICATION_ID") as String?)
    ?.takeIf { it.isNotBlank() }
    ?: System.getenv("ANDROID_APPLICATION_ID")?.takeIf { it.isNotBlank() }
    ?: "com.company.deviceagent"

require(Regex("^[A-Za-z][A-Za-z0-9_]*(\\.[A-Za-z][A-Za-z0-9_]*)+$").matches(configuredApplicationId)) {
    "ANDROID_APPLICATION_ID / RELEASE_APPLICATION_ID must be a valid reverse-DNS Android package name."
}

val configuredAppName: String = (project.findProperty("RELEASE_APP_NAME") as String?)
    ?.takeIf { it.isNotBlank() }
    ?: System.getenv("ANDROID_APP_NAME")?.takeIf { it.isNotBlank() }
    ?: "Device Agent"

val requireReleaseSigning: Boolean = ((project.findProperty("REQUIRE_RELEASE_SIGNING") as String?)
    ?: System.getenv("ANDROID_REQUIRE_RELEASE_SIGNING")
    ?: "false").equals("true", ignoreCase = true)

val debugServerUrl: String = (project.findProperty("SERVER_URL_DEBUG") as String?)
    ?.takeIf { it.isNotBlank() }
    ?: System.getenv("ANDROID_SERVER_URL_DEBUG")?.takeIf { it.isNotBlank() }
    ?: System.getenv("SERVER_URL")?.takeIf { it.isNotBlank() }
    ?: "https://monitor.araza.co.in"

val releaseServerUrl: String = (project.findProperty("SERVER_URL_RELEASE") as String?)
    ?.takeIf { it.isNotBlank() }
    ?: System.getenv("ANDROID_SERVER_URL_RELEASE")?.takeIf { it.isNotBlank() }
    ?: System.getenv("SERVER_URL")?.takeIf { it.isNotBlank() }
    ?: "https://monitor.araza.co.in"

android {
    namespace = "com.company.deviceagent"
    compileSdk = 34

    defaultConfig {
        applicationId = configuredApplicationId
        minSdk = 26
        targetSdk = 34
        testInstrumentationRunner = providers.gradleProperty("QA_INSTRUMENTATION_RUNNER")
            .getOrElse("com.company.deviceagent.WebsiteBrowserInstrumentation")
        versionCode = 9
        versionName = "1.0.8"
        manifestPlaceholders["appName"] = configuredAppName
    }
    buildFeatures {
        buildConfig = true
    }
    signingConfigs {
        if (releaseSigningProps != null) {
            create("release") {
                val sf = releaseSigningProps.getProperty("storeFile")
                if (!sf.isNullOrBlank()) storeFile = file(sf)
                storePassword = releaseSigningProps.getProperty("storePassword")
                keyAlias = releaseSigningProps.getProperty("keyAlias")
                keyPassword = releaseSigningProps.getProperty("keyPassword")
                enableV1Signing = false
                enableV2Signing = true
                enableV3Signing = true
                enableV4Signing = false
            }
        } else if (requireReleaseSigning) {
            error("Release signing is required (REQUIRE_RELEASE_SIGNING=true), but no authorized release keystore configuration was provided.")
        }
    }
    buildTypes {
        debug {
            manifestPlaceholders["cleartext"] = "false"   // HTTPS mandatory even in test/debug builds
            buildConfigField("String", "SERVER_URL", "\"${escapeBuildConfigString(debugServerUrl)}\"")
        }
        release {
            isDebuggable = false
            manifestPlaceholders["cleartext"] = "false"        // HTTPS mandatory in production
            buildConfigField("String", "SERVER_URL", "\"${escapeBuildConfigString(releaseServerUrl)}\"")
            isMinifyEnabled = false
            signingConfigs.findByName("release")?.let { signingConfig = it }
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_21
        targetCompatibility = JavaVersion.VERSION_21
    }
    kotlinOptions { jvmTarget = "21" }
    kotlin {
        jvmToolchain(21)
    }
}


abstract class GenerateEmulatorTrustResources : DefaultTask() {
    @get:Optional
    @get:InputFile
    @get:PathSensitive(PathSensitivity.NONE)
    abstract val caCertificate: RegularFileProperty

    @get:Input
    abstract val serverUrl: Property<String>

    @get:OutputDirectory
    abstract val resources: DirectoryProperty

    @TaskAction
    fun generate() {
        val output = resources.get().asFile
        output.deleteRecursively()
        output.mkdirs()
        val certificate = caCertificate.orNull?.asFile ?: return
        val endpoint = URI(serverUrl.get())
        require(endpoint.scheme == "https" && endpoint.host == "10.0.2.2" && endpoint.userInfo == null) {
            "An emulator lab CA may only be used with an HTTPS URL on 10.0.2.2"
        }

        val parsed = certificate.inputStream().use {
            CertificateFactory.getInstance("X.509").generateCertificate(it)
                as X509Certificate
        }
        parsed.checkValidity()
        require(parsed.basicConstraints >= 0) { "Provide the lab CA certificate, not a server leaf" }

        output.resolve("raw").mkdirs()
        output.resolve("raw/emulator_lab_ca.der").writeBytes(parsed.encoded)
        output.resolve("xml").mkdirs()
        output.resolve("xml/network_security_config.xml").writeText(
            """
            <network-security-config>
                <base-config cleartextTrafficPermitted="false" />
                <domain-config cleartextTrafficPermitted="false">
                    <domain>10.0.2.2</domain>
                    <trust-anchors>
                        <certificates src="@raw/emulator_lab_ca" />
                    </trust-anchors>
                </domain-config>
            </network-security-config>
            """.trimIndent()
        )
    }
}

androidComponents {
    onVariants(selector().withBuildType("debug")) { variant ->
        val trustResources = tasks.register<GenerateEmulatorTrustResources>("generateEmulatorTrustResources") {
            serverUrl.set(debugServerUrl.trim())
            providers.gradleProperty("EMULATOR_LAB_CA_FILE").orNull?.let {
                caCertificate.set(layout.projectDirectory.file(it))
            }
            resources.set(layout.buildDirectory.dir("generated/emulatorTrust"))
        }
        variant.sources.res?.addGeneratedSourceDirectory(trustResources, GenerateEmulatorTrustResources::resources)
    }
}

dependencies {
    // Match the dependency versions available to the debug app when AGP builds the test APK separately.
    androidTestImplementation("androidx.collection:collection:1.1.0")
    androidTestImplementation("androidx.arch.core:core-runtime:2.2.0")
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.security:security-crypto:1.1.0")
    implementation("androidx.work:work-runtime-ktx:2.9.1")
    implementation("com.squareup.okhttp3:okhttp:4.12.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.8.1")
    testImplementation("junit:junit:4.13.2")
}
