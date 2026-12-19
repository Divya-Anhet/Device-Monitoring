plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

fun escapeBuildConfigString(value: String): String =
    value.trim().trimEnd('/').replace("\\", "\\\\").replace("\"", "\\\"")

val debugServerUrl: String = (project.findProperty("SERVER_URL_DEBUG") as String?)
    ?.takeIf { it.isNotBlank() }
    ?: System.getenv("ANDROID_SERVER_URL_DEBUG")?.takeIf { it.isNotBlank() }
    ?: System.getenv("SERVER_URL")?.takeIf { it.isNotBlank() }
    ?: "http://10.0.2.2:8000"

val releaseServerUrl: String = (project.findProperty("SERVER_URL_RELEASE") as String?)
    ?.takeIf { it.isNotBlank() }
    ?: System.getenv("ANDROID_SERVER_URL_RELEASE")?.takeIf { it.isNotBlank() }
    ?: System.getenv("SERVER_URL")?.takeIf { it.isNotBlank() }
    ?: "https://deicemonitoring.duckdns.org"

android {
    namespace = "com.company.deviceagent"
    compileSdk = 34

    defaultConfig {
        applicationId = "com.company.deviceagent"
        minSdk = 26
        targetSdk = 34
        versionCode = 5
        versionName = "1.0.4"
    }
    buildFeatures {
        buildConfig = true
    }
    buildTypes {
        debug {
            manifestPlaceholders["cleartext"] = "true"   // local http dev server only
            buildConfigField("String", "SERVER_URL", "\"${escapeBuildConfigString(debugServerUrl)}\"")
        }
        release {
            manifestPlaceholders["cleartext"] = "false"        // HTTPS mandatory in production
            buildConfigField("String", "SERVER_URL", "\"${escapeBuildConfigString(releaseServerUrl)}\"")
            isMinifyEnabled = false
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions { jvmTarget = "17" }
}

dependencies {
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.security:security-crypto:1.1.0")
    implementation("androidx.work:work-runtime-ktx:2.9.1")
    implementation("com.squareup.okhttp3:okhttp:4.12.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.8.1")
    testImplementation("junit:junit:4.13.2")
}
