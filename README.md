
# Plateforme de gestion de cours universitaires - Architecture 3-tiers AWS

Déploiement, avec **Terraform**, d'une architecture AWS 3-tiers hautement disponible et scalable pour une application web de gestion de cours : connexion, catalogue, inscription aux cours et accès aux supports de cours.

> Projet réalisé dans le cadre du Test 1 (rattrapage) - Cloud Computing AWS.

## Sommaire

1. [Architecture](#architecture)
2. [Mapping des exigences](#mapping-des-exigences)
3. [Structure du dépôt](#structure-du-dépôt)
4. [Application](#application)
5. [Prérequis](#prérequis)
6. [Déploiement](#déploiement)
7. [Plan de tests](#plan-de-tests)
8. [Suppression des ressources](#suppression-des-ressources)
9. [Limites et améliorations possibles](#limites-et-améliorations-possibles)

## Architecture

Le schéma Draw.io se trouve dans [`docs/architecture-3tiers-universite.drawio`](docs/architecture-3tiers-universite.drawio).

```mermaid
flowchart TB
    U[Étudiants - Internet] --> IGW[Internet Gateway]
    IGW --> ALB[Application Load Balancer<br/>subnets publics A et B]

    subgraph APP[Tier Application - subnets privés A et B]
        ASG[Auto Scaling Group<br/>EC2 Apache + PHP, min 2 / max 4]
    end

    ALB --> ASG

    subgraph DATA[Tier Données - subnets privés A et B]
        RDS[(RDS MySQL<br/>Multi-AZ)]
        REDIS[(ElastiCache Redis<br/>primary + replica)]
        EFS[(EFS<br/>mount targets A et B)]
    end

    ASG -->|3306| RDS
    ASG -->|6379| REDIS
    ASG -->|2049 NFS| EFS
    ASG -.->|sortie Internet| NAT[NAT Gateway]
```

| Tier | Services AWS | Rôle |
|---|---|---|
| **Présentation** | Application Load Balancer (subnets publics, 2 AZ) | Reçoit le trafic HTTP, répartit la charge, health checks sur `/health` |
| **Application** | EC2 dans un Auto Scaling Group (subnets privés, 2 AZ) | Serveur Apache + PHP-FPM, logique métier |
| **Données** | RDS MySQL Multi-AZ, ElastiCache Redis, EFS | Base de données, cache et sessions, supports de cours partagés |

Plan d'adressage : VPC `10.0.0.0/16`, subnets publics `10.0.1.0/24` et `10.0.2.0/24`, subnets applicatifs `10.0.11.0/24` et `10.0.12.0/24`, subnets de données `10.0.21.0/24` et `10.0.22.0/24`.

## Mapping des exigences

| Exigence | Solution mise en œuvre |
|---|---|
| **Haute disponibilité** | 2 zones de disponibilité, ALB multi-AZ, RDS Multi-AZ, Redis avec réplica et failover automatique, EFS multi-AZ |
| **Scalabilité** | Scaling horizontal des instances EC2 via l'Auto Scaling Group |
| **Load balancing** | ALB + Target Group, health check HTTP `/health` |
| **Auto scaling** | Politique *Target Tracking* sur le CPU moyen (cible 50 %), min 2 / désiré 2 / max 4 |
| **Base de données** | RDS MySQL 8.0 Multi-AZ, chiffré, non accessible publiquement, subnets dédiés |
| **Cache** | ElastiCache Redis : cache du catalogue (60 s) et sessions utilisateurs partagées |
| **Stockage partagé** | EFS monté sur toutes les instances pour les supports de cours |
| **Sécurité réseau** | Subnets privés, Security Groups chaînés, instances sans IP publique, IMDSv2 obligatoire, EFS et RDS chiffrés |

### Security Groups

| Groupe | Entrant | Source |
|---|---|---|
| `sg-alb` | 80, 443 | `0.0.0.0/0` |
| `sg-app` | 80 | `sg-alb` |
| `sg-rds` | 3306 | `sg-app` |
| `sg-redis` | 6379 | `sg-app` |
| `sg-efs` | 2049 | `sg-app` |

## Structure du dépôt

```
.
├── versions.tf               # Provider AWS
├── variables.tf              # Variables (région, tailles, mots de passe...)
├── network.tf                # VPC, subnets, IGW, NAT, tables de routage
├── security.tf               # Security Groups
├── data.tf                   # RDS, ElastiCache Redis, EFS
├── compute.tf                # Launch Template, ALB, Target Group, ASG, scaling
├── outputs.tf                # URL de l'ALB et endpoints
├── user_data.sh.tpl          # Script de démarrage des instances
├── terraform.tfvars.example  # Exemple de variables à copier
├── app/
│   └── index.php             # Application PHP
└── docs/
    ├── architecture-3tiers-universite.drawio
    └── captures/             # Captures d'écran des tests
```

## Application

Application PHP mono-fichier déployée automatiquement sur chaque instance via le *user data*.

- **Comptes** : inscription et connexion (mots de passe hachés, protection CSRF, requêtes préparées).
- **Catalogue** : liste des cours lue depuis RDS et mise en cache dans Redis pendant 60 secondes.
- **Inscription** : inscription et annulation, avec contrôle de la capacité.
- **Supports de cours** : dépôt par un administrateur sur EFS, téléchargement réservé aux utilisateurs connectés (stockage hors de la racine web).
- **Sessions** : stockées dans Redis, donc partagées entre toutes les instances.
- **Pied de page** : affiche l'instance, la zone de disponibilité et la source du catalogue, pour visualiser le load balancing et le cache.

Un compte administrateur de démonstration est créé au premier démarrage (voir `app/index.php`). Il doit être changé pour tout usage autre qu'une démonstration.

## Prérequis

- [Terraform](https://developer.hashicorp.com/terraform/install) >= 1.5
- [AWS CLI](https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html) configurée avec des identifiants valides
- Un compte AWS (ce projet a été déployé dans un **AWS Academy Learner Lab**, région `us-east-1`)

## Déploiement

```bash
git clone https://github.com/ousemarhim/aws--3tier--infra.git
cd aws--3tier--infra

cp terraform.tfvars.example terraform.tfvars   # Windows : Copy-Item
# puis éditer terraform.tfvars

terraform init
terraform validate
terraform apply
```

Variables à renseigner dans `terraform.tfvars` :

| Variable | Description |
|---|---|
| `region` | Région AWS (`us-east-1` en Learner Lab) |
| `ami_id` | ID de l'AMI Amazon Linux 2023 x86_64 de la région (console EC2 > *Launch instance*) |
| `db_password` | Mot de passe RDS : 8 caractères minimum, sans `'`, `"`, `/`, `@` ni espace |
| `single_nat_gateway` | `true` : une seule NAT Gateway (économique) ; `false` : une par zone (HA complète) |

À la fin de l'`apply` (environ 15 à 20 minutes, principalement à cause de RDS Multi-AZ), l'URL de l'application est affichée dans `alb_dns_name`. Les instances ont besoin de 3 à 5 minutes pour passer *healthy*.

### Adaptations pour AWS Academy Learner Lab

Les comptes Learner Lab imposent des restrictions auxquelles le code est adapté :

- Régions autorisées limitées (`us-east-1`, `us-west-2`).
- Les zones de disponibilité sont fournies par la variable `azs`, car `DescribeAvailabilityZones` est refusé.
- L'AMI est fournie par la variable `ami_id`, car `DescribeImages` et la lecture des paramètres SSM sont refusés.
- La création de rôles IAM est interdite : les instances utilisent le profil existant `LabInstanceProfile` (variable `instance_profile_name`).

## Plan de tests

| Test | Méthode | Résultat attendu |
|---|---|---|
| Accessibilité | Ouvrir l'URL de l'ALB | Catalogue des cours affiché |
| Load balancing | Actualiser plusieurs fois (Ctrl+F5) | L'ID d'instance et la zone changent dans le pied de page |
| Sessions partagées | Se connecter puis actualiser jusqu'au changement d'instance | L'utilisateur reste connecté |
| Cache | Afficher le catalogue deux fois de suite | La source passe de « RDS MySQL » à « Redis (cache) » |
| Base de données | Créer un compte, s'inscrire à un cours | Données persistantes, compteur de places mis à jour |
| Stockage partagé | Déposer un support en administrateur, le télécharger depuis l'autre instance | Fichier disponible depuis toutes les instances |
| Haute disponibilité (application) | Terminer une instance EC2 | Le site reste accessible, l'ASG la remplace |
| Haute disponibilité (base) | RDS > *Reboot with failover* | Bascule vers le standby, site à nouveau fonctionnel |
| Auto scaling | `stress-ng --cpu 2 --timeout 400` sur une instance | Lancement d'instances supplémentaires (max 4) |
| Sécurité | `Test-NetConnection <endpoint RDS> -Port 3306` depuis Internet | `TcpTestSucceeded : False` |

Les captures d'écran correspondantes sont dans [`docs/captures/`](docs/captures/).

## Suppression des ressources

Les ressources (NAT Gateway, RDS Multi-AZ, ALB, ElastiCache) sont facturées à l'heure. À la fin des tests :

```bash
terraform destroy
```

## Limites et améliorations possibles

- Ajouter **HTTPS** : certificat ACM et listener 443 sur l'ALB, avec redirection du port 80.
- Stocker le mot de passe de la base dans **AWS Secrets Manager** au lieu du *user data*.
- Utiliser **S3 + CloudFront** pour les supports de cours volumineux.
- Ajouter **AWS WAF** devant l'ALB et un domaine **Route 53**.
- Utiliser une NAT Gateway par zone (`single_nat_gateway = false`) pour une haute disponibilité complète du réseau sortant.
- Déployer l'application avec un pipeline CI/CD plutôt que via le *user data*.

## Auteur

[ousemarhim](https://github.com/ousemarhim)
